<?php

declare(strict_types=1);

namespace Pig\Scripts;

use Pig\Ai\AnthropicMessagesCompat;
use Pig\Ai\Api;
use Pig\Ai\BedrockCompat;
use Pig\Ai\ClassifierApi;
use Pig\Ai\ClassifierModel;
use Pig\Ai\SystemOneCompat;
use Pig\Ai\ImageApi;
use Pig\Ai\ImageModel;
use Pig\Ai\Model;
use Pig\Ai\ModelJson;
use Pig\Ai\Models;
use Pig\Ai\OpenAiCompat;
use Pig\Ai\Pricing;
use Pig\Ai\ModelCostTier;

/**
 * The built-in catalogue before it is JSON: the generated rows, and the rules upstream's generator
 * applies to them — compat, thinking-level maps, prompt caching, fallbacks, image limits.
 * `build-models.php` writes `files()` to `Models::CATALOGUE_DIR`, which is all `Models` reads; this
 * class is not loaded by pig at all.
 *
 * ### The rows are generated; everything around them is not
 *
 * Each table below carries a `>>> generated` / `<<< generated` pair, and
 * `scripts/generate-models.php` replaces what lies between them from models.dev. Everything else
 * here — the base URLs, Copilot's headers, the two subscription tables, `chat()` — is
 * hand-written and stays that way.
 *
 * **This used to be a transcription, and the docblock called the freeze fidelity**: *"the figures
 * are upstream's at the anchor commit, which is the source a port should agree with rather than
 * whatever models.dev says today"*. That is fidelity to the bytes and not to the mechanism.
 * Upstream has never kept this table by hand — the file pig copied from opens with *"This file is
 * auto-generated … Do not edit manually - run 'npm run generate-models' to update"*, and by
 * upstream HEAD the data is not in git at all. So pig froze a generator's output and then treated
 * the freeze as a decision, and the bill arrived twice: Groq answered `404 … does not exist` for a
 * row `--list-models` still offered, and `gemini-3.8-flash` had to be hand-declared in
 * `models.json` to be reachable. **Neither would have been fixed by moving the port anchor**,
 * because upstream HEAD has no table to move to.
 *
 * So the pin that remains is the one that means something: `d0a4c37` decides every line of
 * *protocol*, and the registry goes back to being what it always was — a directory of what
 * providers currently sell, regenerated when somebody wants it current.
 *
 * ### What the tables can and cannot say
 *
 * Three shapes, and the generator writes what is there rather than widening them:
 * `ANTHROPIC_MODELS` has no images column, because everything Anthropic sells takes images — an
 * assumption the generator **checks and complains about** rather than leaving to be wrong one day;
 * `COPILOT_MODELS` and `AZURE_MODELS` carry an api per row before the rest, because Copilot serves
 * three APIs (Anthropic's for its Claude models) and Azure two (Chat Completions for DeepSeek), and so
 * do the `CATALOGUE_PROVIDERS` tables of Fireworks, both OpenCodes and OpenRouter; the others carry
 * the full nine columns.
 *
 * Adding a provider is adding a table, one line in `chat()` (or in `CATALOGUE_PROVIDERS`) and one
 * row in the generator's `DIRECT` — not changing the rest.
 *
 * `ModelsTest` pins a row per provider and the collision rule, so a regeneration that moved
 * something load-bearing is a red test rather than a surprise.
 */
final class BuiltinCatalog
{
    /**
     * When the rows were last generated — the manifest's `generatedAt`, which a catalog from the
     * catalog server must be newer than to count (`RemoteCatalog::isNewer()`). `generate-models.php`
     * rewrites it with the rows.
     */
    public const string GENERATED_AT = '2027-01-01T06:31:48Z';

    /** Upstream's generator `CODEX_BASE_URL`. */
    private const string OPENAI_CODEX_BASE_URL = 'https://chatgpt.com/backend-api';

    /** Upstream's generator `VERTEX_BASE_URL`, a template `Providers\GoogleVertex` fills from the location. */
    private const string VERTEX_BASE_URL = 'https://{location}-aiplatform.googleapis.com';

    private const string ANTHROPIC_BASE_URL = 'https://api.anthropic.com';

    /**
     * Where Copilot answers for an ordinary account.
     *
     * A token carries the real one: `proxy-ep=proxy.individual.githubcopilot.com` in its
     * claims becomes `api.individual.…`, and an enterprise install answers at
     * `copilot-api.<domain>` instead. So this is the default and not the truth — which is
     * also why Copilot's models carry their `compat` explicitly rather than letting
     * `OpenAiCompat::detect()` work it out from the host: two of the three URLs it can end
     * up with contain no `githubcopilot.com` at all.
     */
    private const string COPILOT_BASE_URL = 'https://api.individual.githubcopilot.com';

    /**
     * Who Copilot is told it is talking to.
     *
     * Upstream's four headers, copied. They are not decoration: the endpoint is VS Code's,
     * and it answers a request that does not claim to be VS Code with a 4xx.
     */
    private const array COPILOT_HEADERS = [
        'User-Agent' => 'GitHubCopilotChat/0.35.0',
        'Editor-Version' => 'vscode/1.107.0',
        'Editor-Plugin-Version' => 'copilot-chat/0.35.0',
        'Copilot-Integration-Id' => 'vscode-chat',
    ];

    /**
     * Upstream's generator `OPENAI_CODEX_ADDITIONAL_TOOLS_MODEL_IDS`: the Codex models that take
     * message-anchored `additional_tools` (`applyOpenAIToolSearchMetadata()`).
     */
    private const array OPENAI_CODEX_ADDITIONAL_TOOLS_MODEL_IDS = [
        'gpt-5.6-sol',
        'gpt-5.6-terra',
        'gpt-5.6-luna',
        'gpt-6-astra',
        'gpt-6-sol',
        'gpt-6-luna',
        'gpt-6.1-sol',
        'gpt-6.1-terra',
        'gpt-6.2-astra',
        'gpt-6.2-sol',
        'gpt-6.3-astra',
    ];

    /**
     * Upstream's generator `DEEPSEEK_V4_THINKING_LEVEL_MAP`, `DEEPSEEK_V4_FLASH_THINKING_LEVEL_MAP` and
     * `AZURE_DEEPSEEK_V4_THINKING_LEVEL_MAP` ("Azure Foundry rejects DeepSeek's own max effort"), for
     * `applyThinkingLevelMetadata()`'s DeepSeek V4 arm.
     */
    private const array DEEPSEEK_V4_THINKING_LEVEL_MAP = ['minimal' => null, 'low' => null, 'medium' => null, 'high' => 'high', 'max' => 'max'];

    private const array DEEPSEEK_V4_FLASH_THINKING_LEVEL_MAP = ['minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'max' => 'max'];

    private const array AZURE_DEEPSEEK_V4_THINKING_LEVEL_MAP = ['minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null];

    /**
     * Upstream's generator `GITHUB_COPILOT_THINKING_LEVEL_OVERRIDES`, copied with its comment:
     * "Checked manually against the authenticated GitHub Copilot /models endpoint on 2026-06-15.
     * Keep this to narrow corrections over models.dev metadata instead of snapshotting Copilot's
     * catalog."
     *
     * @var array<string, array<string, string|null>>
     */
    private const array COPILOT_THINKING_LEVEL_OVERRIDES = [
        'claude-opus-4.8' => ['minimal' => 'low'],
        'claude-opus-5' => ['minimal' => 'low'],
        'claude-sonnet-4.6' => ['minimal' => 'low', 'max' => 'max'],
    ];

    /**
     * Upstream's generator `OPENAI_RESPONSES_NONE_REASONING_MODELS`: the `openai` Responses models
     * whose `off` is the effort `none` (`applyThinkingLevelMetadata()`).
     */
    private const array OPENAI_RESPONSES_NONE_REASONING_MODELS = [
        'gpt-5.1',
        'gpt-5.2',
        'gpt-5.3-codex',
        'gpt-5.4',
        'gpt-5.4-mini',
        'gpt-5.4-nano',
        'gpt-5.5',
        'gpt-5.6-sol',
        'gpt-5.6-terra',
        'gpt-5.6-luna',
        'gpt-6-sol',
        'gpt-6-luna',
    ];

    /**
     * Upstream's generator `ANTHROPIC_ALLOWED_FALLBACK_MODELS`: model => the models Anthropic may
     * answer with in its place (server-side refusal fallback). Each becomes an
     * `AnthropicMessagesCompat::$allowedFallbackModels` entry with the fallback row's own price, and for a
     * `supportsMidConvoEffort` model only fallbacks that are managed-effort too — so Opus 5's single
     * candidate, Opus 4.8, is dropped and Opus 5 sends no `fallbacks` at all.
     */
    private const array ANTHROPIC_ALLOWED_FALLBACK_MODELS = [
        'claude-fable-5' => ['claude-opus-4-8', 'claude-opus-5'],
        'claude-fable-5-2' => ['claude-opus-4-8', 'claude-opus-5'],
        'claude-opus-5' => ['claude-opus-4-8'],
    ];

    /**
     * Upstream's generator `ANTHROPIC_PROMPT_CACHE`, seconds per retention tier: "Anthropic ephemeral
     * entries have a hard five-minute lifetime; `ttl: "1h"` extends it to one hour. Only direct
     * Anthropic is annotated so cache warming does not assume equivalent behavior through proxies."
     */
    private const array ANTHROPIC_PROMPT_CACHE = ['short' => 300, 'long' => 3600];

    /** provider => where its OpenAI-compatible endpoint lives. */
    private const array OPENAI_COMPATIBLE = [
        'cerebras' => 'https://api.cerebras.ai/v1',
        'groq' => 'https://api.groq.com/openai/v1',
        'zai' => 'https://api.z.ai/api/coding/paas/v4',
    ];

    /** Upstream's `xaiProvider()` `baseUrl`, which its generator writes on every xAI row. */
    private const string XAI_BASE_URL = 'https://api.x.ai/v1';

    /**
     * Upstream's generator `XAI_RESPONSES_COMPAT`, the compat its `loadModelsDevData()` writes on every
     * xAI row: xAI's Responses API takes no `prompt_cache_retention`.
     */
    private const array XAI_RESPONSES_COMPAT = ['supportsLongCacheRetention' => false];

    /**
     * Where Mistral's own API lives — upstream's generator writes `baseUrl: "https://api.mistral.ai"`
     * and `api: "mistral-conversations"` on every Mistral model; `Providers\Mistral` adds
     * `/v1/chat/completions`. pig used to send these models to `/v1` on the OpenAI-compatible API.
     */
    private const string MISTRAL_BASE_URL = 'https://api.mistral.ai';

    /**
     * Upstream's generator `ZAI_TOOL_STREAM_UNSUPPORTED_MODELS`: every other z.ai model gets
     * `zaiToolStream: true` in its compat, so its tool calls stream (`tool_stream: true`).
     */
    private const array ZAI_TOOL_STREAM_UNSUPPORTED_MODELS = ['glm-4.5', 'glm-4.5-air', 'glm-4.5-flash', 'glm-4.5v'];

    /**
     * Upstream's Workers AI `NON_NULL_ASSISTANT_CONTENT_MODELS`: "These models reject null content when
     * an assistant message contains only tool calls" (upstream #12194), so they get
     * `requiresNonNullAssistantContent`.
     */
    private const array CLOUDFLARE_WORKERS_AI_NON_NULL_ASSISTANT_CONTENT_MODELS = [
        '@cf/ibm-granite/granite-4.0-h-micro',
        '@cf/meta/llama-3.3-70b-instruct-fp8-fast',
        '@cf/openai/gpt-oss-120b',
        '@cf/openai/gpt-oss-20b',
    ];

    /**
     * Upstream's `OPENAI_MID_CONVO_EFFORT_MODEL_IDS`, "Models that take reasoning effort changes as
     * configuration_update input items": "OpenAI documents configuration_update for the GPT-6
     * family; the Codex backend applies it to the same models (verified November 2026)." On
     * `openai`, `openai-codex` (#12269) and Copilot's Responses API (#12316).
     */
    private const array OPENAI_MID_CONVO_EFFORT_MODEL_IDS = [
        'gpt-6-astra',
        'gpt-6-sol',
        'gpt-6-luna',
        'gpt-6.1-sol',
        'gpt-6.1-terra',
        'gpt-6.2-astra',
        'gpt-6.2-sol',
        'gpt-6.3-astra',
    ];

    /**
     * Upstream's `GPT_6_MODEL_IDS`, whose thinking levels `applyOpenAiFamilyRules()` writes on every
     * Responses API, and `GPT_6_NO_NONE_EFFORT_MODEL_IDS`: "GPT-6 models that reject
     * reasoning.effort "none", so `off` is unavailable. For GPT-6.2 see
     * https://developers.openai.com/api/docs/models/gpt-6.2-sol"
     */
    private const array GPT_6_MODEL_IDS = ['gpt-6-astra', 'gpt-6-sol', 'gpt-6-luna', 'gpt-6.1-sol', 'gpt-6.1-terra', 'gpt-6.2-astra', 'gpt-6.2-sol', 'gpt-6.3-astra'];

    private const array GPT_6_NO_NONE_EFFORT_MODEL_IDS = ['gpt-6-astra', 'gpt-6.1-sol', 'gpt-6.2-astra', 'gpt-6.2-sol', 'gpt-6.3-astra'];

    /**
     * Upstream's Copilot `MID_CONVO_SYSTEM_MESSAGE_MODEL_IDS`: "Copilot-served Responses models outside
     * OpenAI's verified list that follow a developer message sent mid-conversation and keep the prompt
     * cache with it; folded into the leading prompt, the flash models and gpt-5.3-codex ignored it
     * (#12316, checked 2026-11-25)."
     */
    private const array COPILOT_MID_CONVO_SYSTEM_MESSAGE_MODEL_IDS = ['gpt-5.3-codex', 'mai-code-1.1-flash', 'mai-code-2', 'mai-code-2-flash'];

    /**
     * Upstream's generator `OPENAI_TOOL_SEARCH_MODEL_IDS`, which is also its
     * `OPENAI_ADDITIONAL_TOOLS_MODEL_IDS`: the OpenAI models that take client-executed tool search and
     * message-anchored `additional_tools`. "GPT-5.5 and older put tools loaded through tool search or
     * additional_tools in a namespace named after the tool and reject replayed calls without it, so
     * history from other models fails there (#11415). Like Codex, dynamic tool loading therefore
     * starts with GPT-5.6, which does not do this."
     */
    private const array OPENAI_TOOL_SEARCH_MODEL_IDS = [
        'gpt-5.6-sol',
        'gpt-5.6-terra',
        'gpt-5.6-luna',
        'gpt-6-astra',
        'gpt-6-sol',
        'gpt-6-luna',
        'gpt-6.1-sol',
        'gpt-6.1-terra',
        'gpt-6.2-astra',
        'gpt-6.2-sol',
        'gpt-6.3-astra',
    ];

    /**
     * Upstream's generator `OPENAI_MID_CONVO_SYSTEM_MESSAGE_MODEL_IDS`: the OpenAI models that take
     * system messages after the conversation has started — GPT-5.4 and GPT-5.5 as well as every
     * `OPENAI_TOOL_SEARCH_MODEL_IDS` one.
     */
    private const array OPENAI_MID_CONVO_SYSTEM_MESSAGE_MODEL_IDS = [
        'gpt-5.4',
        'gpt-5.4-mini',
        'gpt-5.4-pro',
        'gpt-5.5',
        ...self::OPENAI_TOOL_SEARCH_MODEL_IDS,
    ];

    /**
     * id => [name, context window, max tokens, reasoning, $/Mtok in, out, cache read, cache write]
     *
     * A table rather than 21 constructor calls: the shape is the same every time, and a
     * column that is wrong is easier to see in a column than in a paragraph.
     *
     * A row priced in tiers carries them under the key `tiers`, in every table: one
     * `[input tokens above, in, out, cache read, cache write]` per tier — upstream's `cost.tiers`.
     * And a row whose models.dev entry lists verified efforts carries their map under the key
     * `effortLevelMap`, in every table — the generator's `getEffortThinkingLevelMap()`, which
     * `thinkingLevelMap()` merges where upstream's `applyModelsDevReasoningOptionMetadata()` would.
     *
     * @var array<string, array{0: string, 1: int, 2: int, 3: bool, 4: float, 5: float, 6: float, 7: float, tiers?: list<array{0: int, 1: float, 2: float, 3: float, 4: float}>, effortLevelMap?: array<string, string|null>, noThinkingToggle?: true}>
     */
    private const array ANTHROPIC_MODELS = [
        // >>> generated from models.dev — rewritten by scripts/generate-models.php
        'claude-fable-5' => ['Claude Fable 5', 1_000_000, 128_000, true, 10.0, 50.0, 1.0, 12.5, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'noThinkingToggle' => true],
        'claude-fable-5-1' => ['Claude Fable 5.1', 1_000_000, 128_000, true, 10.0, 50.0, 0.25, 12.5, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'noThinkingToggle' => true],
        'claude-fable-5-2' => ['Claude Fable 5.2', 1_000_000, 128_000, true, 8.0, 40.0, 0.2, 10.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'noThinkingToggle' => true],
        'claude-haiku-4-5' => ['Claude Haiku 4.5 (latest)', 200_000, 64_000, true, 1.0, 5.0, 0.1, 1.25],
        'claude-haiku-4-5-20251001' => ['Claude Haiku 4.5', 200_000, 64_000, true, 1.0, 5.0, 0.1, 1.25],
        'claude-haiku-5-5' => ['Claude Haiku 5.5', 1_000_000, 128_000, true, 0.1, 0.5, 0.01, 0.125, 'tiers' => [[100_000, 0.5, 2.5, 0.05, 0.625]], 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'claude-opus-4-5' => ['Claude Opus 4.5 (latest)', 200_000, 64_000, true, 5.0, 25.0, 0.5, 6.25, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'claude-opus-4-5-20251101' => ['Claude Opus 4.5', 200_000, 64_000, true, 5.0, 25.0, 0.5, 6.25, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'claude-opus-4-6' => ['Claude Opus 4.6', 1_000_000, 128_000, true, 5.0, 25.0, 0.5, 6.25, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'claude-opus-4-7' => ['Claude Opus 4.7', 1_000_000, 128_000, true, 5.0, 25.0, 0.5, 6.25, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'claude-opus-4-8' => ['Claude Opus 4.8', 1_000_000, 128_000, true, 5.0, 25.0, 0.5, 6.25, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'claude-opus-5' => ['Claude Opus 5', 1_000_000, 128_000, true, 5.0, 25.0, 0.5, 6.25, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'claude-opus-5-5' => ['Claude Opus 5.5', 1_000_000, 128_000, true, 4.0, 20.0, 0.2, 5.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'noThinkingToggle' => true],
        'claude-opus-5-6' => ['Claude Opus 5.6', 1_000_000, 128_000, true, 4.0, 20.0, 0.2, 5.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'noThinkingToggle' => true],
        'claude-sonnet-4-6' => ['Claude Sonnet 4.6', 1_000_000, 128_000, true, 3.0, 15.0, 0.3, 3.75, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'claude-sonnet-5' => ['Claude Sonnet 5', 1_000_000, 128_000, true, 2.0, 10.0, 0.2, 2.5, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'claude-sonnet-5-5' => ['Claude Sonnet 5.5', 1_000_000, 128_000, true, 2.0, 10.0, 0.1, 2.5, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'noThinkingToggle' => true],
        'claude-sonnet-5-6' => ['Claude Sonnet 5.6', 1_000_000, 128_000, true, 2.0, 10.0, 0.1, 2.5, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'noThinkingToggle' => true],
        // <<< generated
    ];

    /**
     * @var array<string, array{0: string, 1: int, 2: int, 3: bool, 4: bool, 5: float, 6: float, 7: float, 8: float}>
     */
    private const array CEREBRAS_MODELS = [
        // >>> generated from models.dev — rewritten by scripts/generate-models.php
        'gpt-oss-120b' => ['GPT OSS 120B', 131_072, 40_960, true, false, 0.35, 0.75, 0.35, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'inkling-2-small' => ['Inkling 2 Small', 262_144, 40_960, true, true, 0.19, 1.5, 0.19, 0.0, 'effortLevelMap' => ['off' => 'none', 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'qwen-3.8-27b' => ['Qwen3.8 27B', 131_072, 40_960, true, true, 0.99, 1.49, 0.99, 0.0, 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        // <<< generated
    ];

    /**
     * @var array<string, array{0: string, 1: int, 2: int, 3: bool, 4: bool, 5: float, 6: float, 7: float, 8: float}>
     */
    private const array GROQ_MODELS = [
        // >>> generated from models.dev — rewritten by scripts/generate-models.php
        'openai/gpt-oss-120b' => ['GPT OSS 120B', 131_072, 65_536, true, false, 0.33, 0.71, 0.17, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'openai/gpt-oss-20b' => ['GPT OSS 20B', 131_072, 65_536, true, false, 0.17, 0.36, 0.09, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'openai/gpt-oss-safeguard-20b' => ['Safety GPT OSS 20B', 131_072, 65_536, true, false, 0.17, 0.36, 0.09, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'qwen/qwen3.8-27b' => ['Qwen3.8 27B', 131_072, 16_384, true, true, 0.8, 4.0, 0.0, 0.0, 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        // <<< generated
    ];

    /**
     * Mistral's own API, `mistral-conversations` (`Providers\Mistral`), as upstream's generator
     * routes them. A reasoning row's `thinkingLevelMap` is its verified efforts — "Models with
     * effort values use `reasoning_effort` with these levels. Reasoning models without them
     * (Magistral) use `prompt_mode`." The maps were written from upstream's published catalogue
     * (`@earendil-works/pi-ai` 1.1.0) as models.dev was not reachable; the rest of each row is the
     * last regeneration's, so the generator's tenth-of-input cache-read price for a model models.dev
     * gives none arrives with the next one.
     *
     * @var array<string, array{0: string, 1: int, 2: int, 3: bool, 4: bool, 5: float, 6: float, 7: float, 8: float, thinkingLevelMap?: array<string, string|null>}>
     */
    private const array MISTRAL_MODELS = [
        // >>> generated from models.dev — rewritten by scripts/generate-models.php
        'codestral-2508' => ['Codestral 25.08', 256_000, 8_192, false, false, 0.3, 0.9, 0.03, 0.0],
        'codestral-latest' => ['Codestral (latest)', 256_000, 4_096, false, false, 0.3, 0.9, 0.03, 0.0],
        'deepseek-v4-1-flash-1017' => ['DeepSeek V4.1 Flash 1017', 1_048_576, 128_000, true, true, 0.3, 1.2, 0.007, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'magistral-medium-latest' => ['Magistral Medium (latest)', 262_144, 262_144, true, true, 1.5, 7.5, 0.15, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => null, 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'ministral-14b-2512' => ['Ministral 3 14B', 262_144, 262_144, false, true, 0.2, 0.2, 0.02, 0.0],
        'ministral-14b-latest' => ['Ministral 3 14B (latest)', 262_144, 262_144, false, true, 0.2, 0.2, 0.02, 0.0],
        'ministral-3b-2512' => ['Ministral 3 3B', 131_072, 131_072, false, true, 0.1, 0.1, 0.01, 0.0],
        'ministral-3b-latest' => ['Ministral 3 3B (latest)', 131_072, 131_072, false, true, 0.1, 0.1, 0.01, 0.0],
        'ministral-8b-2512' => ['Ministral 3 8B', 262_144, 262_144, false, true, 0.15, 0.15, 0.015, 0.0],
        'ministral-8b-latest' => ['Ministral 3 8B (latest)', 262_144, 262_144, false, true, 0.15, 0.15, 0.015, 0.0],
        'mistral-5-flash' => ['Mistral 5 Flash', 1_048_576, 256_000, true, true, 0.21, 0.6, 0.025, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'mistral-5-nano' => ['Mistral 5 Nano', 1_048_576, 256_000, true, true, 0.105, 0.3, 0.0125, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'mistral-large-2512' => ['Mistral Large 3', 262_144, 262_144, false, true, 0.5, 1.5, 0.05, 0.0],
        'mistral-large-4' => ['Mistral Large 4', 1_048_576, 262_144, true, true, 0.7, 2.1, 0.07, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'mistral-large-latest' => ['Mistral Large (latest)', 1_048_576, 262_144, true, true, 0.7, 2.1, 0.07, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'mistral-medium-2604' => ['Mistral Medium 3.5', 262_144, 262_144, true, true, 1.5, 7.5, 0.15, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => null, 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'mistral-medium-latest' => ['Mistral Medium (latest)', 262_144, 262_144, true, true, 1.5, 7.5, 0.15, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => null, 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'mistral-small-2603' => ['Mistral Small 4', 262_144, 256_000, true, true, 0.15, 0.6, 0.015, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => null, 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'mistral-small-latest' => ['Mistral Small (latest)', 262_144, 256_000, true, true, 0.15, 0.6, 0.015, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => null, 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'voxtral-small-2507' => ['Voxtral Small', 32_768, 32_000, false, false, 0.1, 0.3, 0.01, 0.0],
        'voxtral-small-latest' => ['Voxtral Small (latest)', 32_768, 32_000, false, false, 0.1, 0.3, 0.01, 0.0],
        'zai-glm-5-3' => ['GLM-5.3', 1_048_576, 131_072, true, false, 1.4, 4.4, 0.14, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'zai-glm-5-3-flash' => ['GLM-5.3-Flash', 1_048_576, 131_072, true, true, 0.15, 0.5, 0.03, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'zai-glm-5-4' => ['GLM-5.4', 1_048_576, 128_000, true, true, 1.4, 4.4, 0.18, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        // <<< generated
    ];

    /**
     * @var array<string, array{0: string, 1: int, 2: int, 3: bool, 4: bool, 5: float, 6: float, 7: float, 8: float}>
     */
    private const array XAI_MODELS = [
        // >>> generated from models.dev — rewritten by scripts/generate-models.php
        'grok-4.3' => ['Grok 4.3', 1_000_000, 30_000, true, true, 1.25, 2.5, 0.2, 0.0, 'tiers' => [[200_000, 2.5, 5.0, 0.4, 0.0]], 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'grok-4.5' => ['Grok 4.5', 500_000, 500_000, true, true, 2.0, 6.0, 0.3, 0.0, 'tiers' => [[200_000, 4.0, 12.0, 0.6, 0.0]], 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'grok-4.6' => ['Grok 4.6', 500_000, 500_000, true, true, 2.0, 6.0, 0.5, 0.0, 'tiers' => [[200_000, 4.0, 12.0, 1.0, 0.0]], 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'grok-4.7' => ['Grok 4.7', 500_000, 500_000, true, true, 2.0, 6.0, 0.5, 0.0, 'tiers' => [[200_000, 4.0, 12.0, 1.0, 0.0]], 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        // <<< generated
    ];

    /**
     * z.ai's coding plan. The generator reads models.dev's `zai-coding-plan` entry for these (the
     * plan's own list, priced from `zai` where that lists the model) and writes each one's verified
     * efforts as its `thinkingLevelMap` — GLM-5.2's with `off: "none"`. The rows below are from before
     * that, so they carry no maps and list the pay-as-you-go API's models; the next regeneration
     * replaces them. `table()` gives a row with a map `supportsReasoningEffort`, as upstream does.
     *
     * @var array<string, array{0: string, 1: int, 2: int, 3: bool, 4: bool, 5: float, 6: float, 7: float, 8: float, thinkingLevelMap?: array<string, string|null>}>
     */
    private const array ZAI_MODELS = [
        // >>> generated from models.dev — rewritten by scripts/generate-models.php
        'glm-5.3' => ['GLM-5.3', 1_000_000, 131_072, true, false, 1.4, 4.4, 0.26, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max'], 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'glm-5.3-flash' => ['GLM-5.3-Flash', 1_000_000, 131_072, true, true, 0.15, 0.5, 0.03, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max'], 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'glm-5.4' => ['GLM-5.4', 1_000_000, 131_072, true, true, 1.4, 4.4, 0.26, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max'], 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        // <<< generated
    ];

    /**
     * OpenAI's own, which speak the Responses API rather than chat-completions.
     *
     * The windows of gpt-5.4, gpt-5.5, the GPT-5.6 trio and GPT-6 are the generator's 272k cap
     * (`openAiTemporaryOverrides()`, upstream's `OPENAI_SHORT_CONTEXT_CAPPED_MODEL_IDS`) and not
     * models.dev's 1,050,000 — the window is where compaction fires, so a conversation is compacted
     * before it reaches OpenAI's long-context price, which the `tiers` on those rows record.
     *
     * @var array<string, array{0: string, 1: int, 2: int, 3: bool, 4: bool, 5: float, 6: float, 7: float, 8: float, tiers?: list<array{0: int, 1: float, 2: float, 3: float, 4: float}>, effortLevelMap?: array<string, string|null>}>
     */
    private const array OPENAI_MODELS = [
        // >>> generated from models.dev — rewritten by scripts/generate-models.php
        'gpt-4.1' => ['GPT-4.1', 1_047_576, 32_768, false, true, 2.0, 8.0, 0.5, 0.0],
        'gpt-4.1-mini' => ['GPT-4.1 mini', 1_047_576, 32_768, false, true, 0.4, 1.6, 0.1, 0.0],
        'gpt-4o' => ['GPT-4o', 128_000, 16_384, false, true, 2.5, 10.0, 1.25, 0.0],
        'gpt-4o-2024-08-06' => ['GPT-4o (2024-08-06)', 128_000, 16_384, false, true, 2.5, 10.0, 1.25, 0.0],
        'gpt-4o-2024-11-20' => ['GPT-4o (2024-11-20)', 128_000, 16_384, false, true, 2.5, 10.0, 1.25, 0.0],
        'gpt-4o-mini' => ['GPT-4o mini', 128_000, 16_384, false, true, 0.15, 0.6, 0.075, 0.0],
        'gpt-5.1' => ['GPT-5.1', 400_000, 128_000, true, true, 1.25, 10.0, 0.125, 0.0, 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'gpt-5.2' => ['GPT-5.2', 400_000, 128_000, true, true, 1.75, 14.0, 0.175, 0.0, 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'gpt-5.2-pro' => ['GPT-5.2 Pro', 400_000, 128_000, true, true, 21.0, 168.0, 0.0, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => null, 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'gpt-5.3-codex' => ['GPT-5.3 Codex', 400_000, 128_000, true, true, 1.75, 14.0, 0.175, 0.0, 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'gpt-5.4' => ['GPT-5.4', 272_000, 128_000, true, true, 2.5, 15.0, 0.25, 0.0, 'tiers' => [[272_000, 5.0, 22.5, 0.5, 0.0]], 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'gpt-5.4-mini' => ['GPT-5.4 mini', 400_000, 128_000, true, true, 0.75, 4.5, 0.075, 0.0, 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'gpt-5.4-nano' => ['GPT-5.4 nano', 400_000, 128_000, true, true, 0.2, 1.25, 0.02, 0.0, 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'gpt-5.4-pro' => ['GPT-5.4 Pro', 1_050_000, 128_000, true, true, 30.0, 180.0, 0.0, 0.0, 'tiers' => [[272_000, 60.0, 270.0, 0.0, 0.0]], 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => null, 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'gpt-5.5' => ['GPT-5.5', 272_000, 128_000, true, true, 5.0, 30.0, 0.5, 0.0, 'tiers' => [[272_000, 10.0, 45.0, 1.0, 0.0]], 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'gpt-5.5-pro' => ['GPT-5.5 Pro', 1_050_000, 128_000, true, true, 30.0, 180.0, 0.0, 0.0, 'tiers' => [[272_000, 60.0, 270.0, 0.0, 0.0]], 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => null, 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'gpt-5.6-luna' => ['GPT-5.6 Luna', 272_000, 128_000, true, true, 0.2, 1.2, 0.02, 0.25, 'tiers' => [[272_000, 0.4, 1.8, 0.04, 0.5]], 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'gpt-5.6-sol' => ['GPT-5.6 Sol', 272_000, 128_000, true, true, 4.0, 20.0, 0.4, 5.0, 'tiers' => [[272_000, 8.0, 30.0, 0.8, 10.0]], 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'gpt-5.6-terra' => ['GPT-5.6 Terra', 272_000, 128_000, true, true, 2.0, 12.0, 0.2, 2.5, 'tiers' => [[272_000, 4.0, 18.0, 0.4, 5.0]], 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'gpt-6-astra' => ['GPT-6 Astra', 272_000, 128_000, true, true, 10.0, 50.0, 1.0, 12.5, 'tiers' => [[272_000, 20.0, 75.0, 2.0, 25.0]], 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'gpt-6-astra-healthcare' => ['GPT-6 Astra Healthcare', 1_050_000, 128_000, true, true, 10.0, 50.0, 1.0, 0.0, 'tiers' => [[272_000, 20.0, 75.0, 2.0, 0.0]], 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'gpt-6-luna' => ['GPT-6 Luna', 272_000, 128_000, true, true, 0.1, 0.5, 0.01, 0.125, 'tiers' => [[272_000, 0.2, 0.75, 0.02, 0.25]], 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'gpt-6-luna-healthcare' => ['GPT-6 Luna Healthcare', 1_050_000, 128_000, true, true, 0.1, 0.5, 0.01, 0.125, 'tiers' => [[272_000, 0.2, 0.75, 0.02, 0.25]], 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'gpt-6-sol' => ['GPT-6 Sol', 272_000, 128_000, true, true, 2.0, 10.0, 0.2, 2.5, 'tiers' => [[272_000, 4.0, 15.0, 0.4, 5.0]], 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'gpt-6.1-sol' => ['GPT-6.1 Sol', 272_000, 128_000, true, true, 2.0, 10.0, 0.1, 2.5, 'tiers' => [[272_000, 4.0, 15.0, 0.2, 5.0]], 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'gpt-6.1-sol-healthcare' => ['GPT-6.1 Sol Healthcare', 1_050_000, 128_000, true, true, 2.0, 10.0, 0.1, 0.0, 'tiers' => [[272_000, 4.0, 15.0, 0.2, 0.0]], 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'gpt-6.1-terra' => ['GPT-6.1 Terra', 272_000, 128_000, true, true, 1.0, 5.0, 0.05, 1.25, 'tiers' => [[272_000, 2.0, 7.5, 0.1, 2.5]], 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'gpt-6.1-terra-healthcare' => ['GPT-6.1 Terra Healthcare', 1_050_000, 128_000, true, true, 1.0, 5.0, 0.05, 1.25, 'tiers' => [[272_000, 2.0, 7.5, 0.1, 2.5]], 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'gpt-6.2-astra' => ['GPT-6.2 Astra', 272_000, 128_000, true, true, 8.0, 40.0, 0.4, 10.0, 'tiers' => [[272_000, 16.0, 60.0, 0.8, 20.0]], 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'gpt-6.2-astra-healthcare' => ['GPT-6.2 Astra Healthcare', 1_050_000, 128_000, true, true, 8.0, 40.0, 0.4, 10.0, 'tiers' => [[272_000, 16.0, 60.0, 0.8, 20.0]], 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'gpt-6.2-sol' => ['GPT-6.2 Sol', 272_000, 128_000, true, true, 2.0, 10.0, 0.1, 2.5, 'tiers' => [[272_000, 4.0, 15.0, 0.2, 5.0]], 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'gpt-6.2-sol-healthcare' => ['GPT-6.2 Sol Healthcare', 1_050_000, 128_000, true, true, 2.0, 10.0, 0.1, 2.5, 'tiers' => [[272_000, 4.0, 15.0, 0.2, 5.0]], 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'gpt-6.3-astra' => ['GPT-6.3 Astra', 272_000, 128_000, true, true, 8.0, 40.0, 0.4, 10.0, 'tiers' => [[272_000, 16.0, 60.0, 0.8, 20.0]], 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'gpt-6.3-astra-healthcare' => ['GPT-6.3 Astra Healthcare', 1_050_000, 128_000, true, true, 8.0, 40.0, 0.4, 10.0, 'tiers' => [[272_000, 16.0, 60.0, 0.8, 20.0]], 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'gpt-daybreak-blue-latest' => ['Daybreak Blue', 1_050_000, 128_000, true, true, 5.0, 30.0, 0.5, 6.25, 'tiers' => [[272_000, 10.0, 45.0, 1.0, 12.5]], 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'gpt-daybreak-red-latest' => ['Daybreak Red', 400_000, 128_000, true, true, 12.5, 75.0, 1.25, 15.625, 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        // <<< generated
    ];

    /**
     * Google's, on the Generative Language API.
     *
     * A row's `thinkingLevelMap` is the generator's `getGoogleThinkingLevelMap()`, upstream's: the
     * verified efforts models.dev lists for the model, or Gemma 4's fixed map — only `MINIMAL` and
     * `HIGH`, and no `off` — with the generator's measured corrections merged over it for the rows
     * whose endpoint refuses a level (see `scripts/generate-models.php`). Until this round the
     * generator wrote only the corrections, so Gemma 4 was offered `low` and `medium` and sent them.
     * The maps here were written from upstream's published catalogue (`@earendil-works/pi-ai`
     * 1.1.0, which its generator built from models.dev), as models.dev was not reachable to
     * regenerate; the other columns are the last regeneration's. `gemini-flash-latest` and
     * `gemini-flash-lite-latest` read their prices from the models they alias, as the generator does.
     *
     * @var array<string, array{0: string, 1: int, 2: int, 3: bool, 4: bool, 5: float, 6: float, 7: float, 8: float, thinkingLevelMap?: array<string, string|null>, tiers?: list<array{0: int, 1: float, 2: float, 3: float, 4: float}>}>
     */
    private const array GOOGLE_MODELS = [
        // >>> generated from models.dev — rewritten by scripts/generate-models.php
        'deep-research-max-preview-04-2026' => ['Deep Research Max Preview (Apr-21-2026)', 1_048_576, 65_536, true, true, 2.0, 12.0, 0.2, 0.0, 'tiers' => [[200_000, 4.0, 18.0, 0.4, 0.0]]],
        'deep-research-preview-04-2026' => ['Deep Research Preview (Apr-21-2026)', 1_048_576, 65_536, true, true, 2.0, 12.0, 0.2, 0.0, 'tiers' => [[200_000, 4.0, 18.0, 0.4, 0.0]]],
        'gemini-2.5-flash' => ['Gemini 2.5 Flash', 1_048_576, 65_536, true, true, 0.3, 2.5, 0.03, 0.0],
        'gemini-2.5-flash-lite' => ['Gemini 2.5 Flash-Lite', 1_048_576, 65_536, true, true, 0.1, 0.4, 0.01, 0.0],
        'gemini-2.5-pro' => ['Gemini 2.5 Pro', 1_048_576, 65_536, true, true, 1.5, 7.5, 0.15, 0.0],
        'gemini-3-flash-preview' => ['Gemini 3 Flash Preview', 1_048_576, 65_536, true, true, 0.5, 3.0, 0.05, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'gemini-3.1-flash-lite' => ['Gemini 3.1 Flash Lite', 1_048_576, 65_536, true, true, 0.25, 1.5, 0.025, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'gemini-3.1-flash-live-preview' => ['Gemini 3.1 Flash Live Preview', 131_072, 65_536, true, true, 0.75, 4.5, 0.0, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'gemini-3.1-pro-preview' => ['Gemini 3.1 Pro Preview', 1_048_576, 65_536, true, true, 2.0, 12.0, 0.2, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null], 'tiers' => [[200_000, 4.0, 18.0, 0.4, 0.0]]],
        'gemini-3.1-pro-preview-customtools' => ['Gemini 3.1 Pro Preview Custom Tools', 1_048_576, 65_536, true, true, 2.0, 12.0, 0.2, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null], 'tiers' => [[200_000, 4.0, 18.0, 0.4, 0.0]]],
        'gemini-3.5-flash' => ['Gemini 3.5 Flash', 1_048_576, 65_536, true, true, 1.5, 7.5, 0.15, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'gemini-3.5-flash-lite' => ['Gemini 3.5 Flash Lite', 1_048_576, 65_536, true, true, 0.3, 2.5, 0.03, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'gemini-3.6-flash' => ['Gemini 3.6 Flash', 1_048_576, 65_536, true, true, 1.5, 7.5, 0.15, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'gemini-3.7-flash' => ['Gemini 3.7 Flash', 1_048_576, 65_536, true, true, 1.5, 7.5, 0.15, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'gemini-3.8-flash' => ['Gemini 3.8 Flash', 1_048_576, 65_536, true, true, 1.5, 7.5, 0.15, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'gemini-4-argon' => ['Gemini 4 Argon', 1_048_576, 65_536, true, true, 4.0, 20.0, 0.2, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'gemini-4-carbon' => ['Gemini 4 Carbon', 1_048_576, 65_536, true, true, 4.0, 20.0, 0.2, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'gemini-4-hydrogen' => ['Gemini 4 Hydrogen', 1_048_576, 65_536, true, true, 1.5, 7.5, 0.075, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'gemini-4-neon' => ['Gemini 4 Neon', 1_048_576, 65_536, true, true, 3.0, 15.0, 0.15, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'gemini-flash-latest' => ['Gemini Flash Latest', 1_048_576, 65_536, true, true, 1.5, 7.5, 0.15, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'gemini-flash-lite-latest' => ['Gemini Flash-Lite Latest', 1_048_576, 65_536, true, true, 0.25, 1.5, 0.025, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'gemini-helium' => ['Gemini Helium', 1_048_576, 65_536, true, true, 1.5, 7.5, 0.075, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'gemini-pro-latest' => ['Gemini Pro Latest', 1_048_576, 65_536, true, true, 2.0, 12.0, 0.2, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null], 'tiers' => [[200_000, 4.0, 18.0, 0.4, 0.0]]],
        'gemma-4-26b-a4b-it' => ['Gemma 4 26B A4B IT', 262_144, 32_768, true, true, 0.0, 0.0, 0.0, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => 'MINIMAL', 'low' => null, 'medium' => null, 'high' => 'HIGH']],
        'gemma-4-31b-it' => ['Gemma 4 31B IT', 262_144, 32_768, true, true, 0.0, 0.0, 0.0, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => 'MINIMAL', 'low' => null, 'medium' => null, 'high' => 'HIGH']],
        // <<< generated
    ];

    /**
     * Gemini on Vertex AI (`Providers\GoogleVertex`), as upstream's generator writes the `google-vertex`
     * provider (`processGoogleModels()`'s second half): "The google-vertex models.dev catalog also
     * includes Claude, OpenAI, and other MaaS models that do not use the @google/genai Gemini streaming
     * path", so only the `gemini-` ids that take tools, `gemini-3.1-flash-lite-preview` left out; the
     * two `-latest` aliases read the models they alias; the map is `getGoogleThinkingLevelMap()`; and the
     * cost is the input, output and cache-read rates alone — no tiers, no cache writes, and 0.03 for
     * Gemini 2.5 Flash's cache reads, "models.dev reports Vertex cache_read/cache_write values for
     * Gemini 2.5 Flash that do not match the official Gemini API standard pricing table".
     *
     * Every row is served at `https://{location}-aiplatform.googleapis.com`, a template the provider
     * fills from the location (`resolveCustomBaseUrl()` treats it as no base URL at all).
     *
     * The rows were written from upstream's published catalogue (`@earendil-works/pi-ai` 1.1.0, which
     * its generator built from models.dev), as models.dev was not reachable to regenerate.
     *
     * @var array<string, array{0: string, 1: int, 2: int, 3: bool, 4: bool, 5: float, 6: float, 7: float, 8: float, thinkingLevelMap?: array<string, string|null>}>
     */
    private const array GOOGLE_VERTEX_MODELS = [
        // >>> generated from models.dev — rewritten by scripts/generate-models.php
        'gemini-3-flash-preview' => ['Gemini 3 Flash Preview', 1_048_576, 65_536, true, true, 0.5, 3.0, 0.05, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'gemini-3.1-flash-lite' => ['Gemini 3.1 Flash Lite', 1_048_576, 65_536, true, true, 0.25, 1.5, 0.025, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'gemini-3.1-pro-preview' => ['Gemini 3.1 Pro Preview', 1_048_576, 65_536, true, true, 2.0, 12.0, 0.2, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'gemini-3.1-pro-preview-customtools' => ['Gemini 3.1 Pro Preview Custom Tools', 1_048_576, 65_536, true, true, 2.0, 12.0, 0.2, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'gemini-3.5-flash' => ['Gemini 3.5 Flash', 1_048_576, 65_536, true, true, 1.5, 9.0, 0.15, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'gemini-3.5-flash-lite' => ['Gemini 3.5 Flash Lite', 1_048_576, 65_536, true, true, 0.3, 2.5, 0.03, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'gemini-3.6-flash' => ['Gemini 3.6 Flash', 1_048_576, 65_536, true, true, 1.5, 7.5, 0.15, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'gemini-3.7-flash' => ['Gemini 3.7 Flash', 1_048_576, 65_536, true, true, 1.5, 7.5, 0.15, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'gemini-3.8-flash' => ['Gemini 3.8 Flash', 1_048_576, 65_536, true, true, 1.5, 7.5, 0.15, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'gemini-4-argon' => ['Gemini 4 Argon', 1_048_576, 65_536, true, true, 4.0, 20.0, 0.2, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'gemini-4-carbon' => ['Gemini 4 Carbon', 1_048_576, 65_536, true, true, 4.0, 20.0, 0.2, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'gemini-4-hydrogen' => ['Gemini 4 Hydrogen', 1_048_576, 65_536, true, true, 1.5, 7.5, 0.075, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'gemini-4-neon' => ['Gemini 4 Neon', 1_048_576, 65_536, true, true, 3.0, 15.0, 0.15, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'gemini-helium' => ['Gemini Helium', 1_048_576, 65_536, true, true, 1.5, 7.5, 0.075, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        // <<< generated
    ];

    /**
     * Amazon Bedrock's (`Providers\Bedrock`), as upstream's generator writes the `amazon-bedrock`
     * provider: every model models.dev lists that takes tools, except the ones only an inference
     * profile serves (`BEDROCK_INFERENCE_PROFILE_ONLY_MODEL_IDS`, `anthropic.claude-opus-5`), AI21's
     * Jamba ("These models doesn't support tool use in streaming mode") and Mistral 7B Instruct v0
     * ("These models doesn't support system messages"); priced with models.dev's tiers; and
     * `compat: {supportsStrictMode: true}` — the row's `strictMode` — where models.dev says
     * `structured_output`. The thinking maps are mostly not in the rows: upstream's generator writes
     * them from the ids (`applyThinkingLevelMetadata()`), which is `thinkingLevelMap()` below; the
     * flat `reasoning_effort` families (Kimi K3, GLM-5.3) carry models.dev's effort map as their
     * `thinkingLevelMap` (upstream #12551), and `noThinkingToggle` marks a Claude that cannot turn
     * thinking off.
     *
     * The base URL is per row, upstream's `getBedrockBaseUrl()`: `eu.` inference profiles at
     * `bedrock-runtime.eu-central-1.amazonaws.com`, everything else at `us-east-1`'s — which the provider
     * only pins when no region or profile is configured.
     *
     * The rows were written from upstream's published catalogue (`@earendil-works/pi-ai` 1.1.0), as
     * models.dev was not reachable to regenerate.
     *
     * @var array<string, array{0: string, 1: int, 2: int, 3: bool, 4: bool, 5: float, 6: float, 7: float, 8: float, tiers?: list<array{0: int, 1: float, 2: float, 3: float, 4: float}>, strictMode?: true, thinkingLevelMap?: array<string, string|null>, noThinkingToggle?: true}>
     */
    private const array AMAZON_BEDROCK_MODELS = [
        // >>> generated from models.dev — rewritten by scripts/generate-models.php
        'amazon.nova-2-lite-v1:0' => ['Nova 2 Lite', 1_000_000, 65_535, true, true, 0.33, 2.75, 0.0825, 0.0],
        'amazon.nova-lite-v1:0' => ['Nova Lite', 300_000, 10_000, false, true, 0.06, 0.24, 0.015, 0.0],
        'amazon.nova-micro-v1:0' => ['Nova Micro', 128_000, 10_000, false, false, 0.035, 0.14, 0.00875, 0.0],
        'amazon.nova-pro-v1:0' => ['Nova Pro', 300_000, 10_000, false, true, 0.8, 3.2, 0.2, 0.0],
        'anthropic.claude-fable-5' => ['Claude Fable 5', 1_000_000, 128_000, true, true, 11.0, 55.0, 1.1, 13.75, 'strictMode' => true, 'noThinkingToggle' => true],
        'anthropic.claude-fable-5-1' => ['Claude Fable 5.1', 1_000_000, 128_000, true, true, 11.0, 55.0, 0.275, 13.75, 'strictMode' => true, 'noThinkingToggle' => true],
        'anthropic.claude-fable-5-2' => ['Claude Fable 5.2', 1_000_000, 128_000, true, true, 8.8, 44.0, 0.22, 11.0, 'strictMode' => true, 'noThinkingToggle' => true],
        'anthropic.claude-haiku-4-5-20251001-v1:0' => ['Claude Haiku 4.5', 200_000, 64_000, true, true, 1.1, 5.5, 0.11, 1.375, 'strictMode' => true],
        'anthropic.claude-haiku-5-5' => ['Claude Haiku 5.5', 1_000_000, 128_000, true, true, 0.11, 0.55, 0.011, 0.1375, 'tiers' => [[100_000, 0.55, 2.75, 0.055, 0.6875]], 'strictMode' => true],
        'anthropic.claude-opus-4-1-20250805-v1:0' => ['Claude Opus 4.1', 200_000, 32_000, true, true, 15.0, 75.0, 1.5, 18.75],
        'anthropic.claude-opus-4-5-20251101-v1:0' => ['Claude Opus 4.5', 200_000, 64_000, true, true, 5.5, 27.5, 0.55, 6.875, 'strictMode' => true],
        'anthropic.claude-opus-4-6-v1' => ['Claude Opus 4.6', 1_000_000, 128_000, true, true, 5.5, 27.5, 0.55, 6.875, 'strictMode' => true],
        'anthropic.claude-opus-4-7' => ['Claude Opus 4.7', 1_000_000, 128_000, true, true, 5.5, 27.5, 0.55, 6.875, 'strictMode' => true],
        'anthropic.claude-opus-4-8' => ['Claude Opus 4.8', 1_000_000, 128_000, true, true, 5.5, 27.5, 0.55, 6.875, 'strictMode' => true],
        'anthropic.claude-opus-5-5' => ['Claude Opus 5.5', 1_000_000, 128_000, true, true, 4.4, 22.0, 0.22, 5.5, 'strictMode' => true, 'noThinkingToggle' => true],
        'anthropic.claude-sonnet-4-5-20250929-v1:0' => ['Claude Sonnet 4.5', 200_000, 64_000, true, true, 3.3, 16.5, 0.33, 4.125, 'strictMode' => true],
        'anthropic.claude-sonnet-4-6' => ['Claude Sonnet 4.6', 1_000_000, 128_000, true, true, 3.3, 16.5, 0.33, 4.125, 'strictMode' => true],
        'anthropic.claude-sonnet-5' => ['Claude Sonnet 5', 1_000_000, 128_000, true, true, 2.2, 11.0, 0.22, 2.75, 'strictMode' => true],
        'anthropic.claude-sonnet-5-5' => ['Claude Sonnet 5.5', 1_000_000, 128_000, true, true, 2.2, 11.0, 0.11, 2.75, 'strictMode' => true, 'noThinkingToggle' => true],
        'apac.amazon.nova-lite-v1:0' => ['Nova Lite (APAC)', 300_000, 10_000, false, true, 0.063, 0.252, 0.01575, 0.063],
        'apac.amazon.nova-micro-v1:0' => ['Nova Micro (APAC)', 128_000, 10_000, false, false, 0.037, 0.148, 0.00925, 0.037],
        'apac.amazon.nova-pro-v1:0' => ['Nova Pro (APAC)', 300_000, 10_000, false, true, 0.84, 3.36, 0.21, 0.84],
        'au.anthropic.claude-haiku-4-5-20251001-v1:0' => ['Claude Haiku 4.5 (AU)', 200_000, 64_000, true, true, 1.1, 5.5, 0.11, 1.375, 'strictMode' => true],
        'au.anthropic.claude-haiku-5-5' => ['Claude Haiku 5.5 (AU)', 1_000_000, 128_000, true, true, 0.11, 0.55, 0.011, 0.1375, 'tiers' => [[100_000, 0.55, 2.75, 0.055, 0.6875]], 'strictMode' => true],
        'au.anthropic.claude-opus-4-6-v1' => ['AU Anthropic Claude Opus 4.6', 1_000_000, 128_000, true, true, 5.5, 27.5, 0.55, 6.875, 'strictMode' => true],
        'au.anthropic.claude-opus-4-7' => ['Claude Opus 4.7 (AU)', 1_000_000, 128_000, true, true, 5.5, 27.5, 0.55, 6.875, 'strictMode' => true],
        'au.anthropic.claude-opus-4-8' => ['Claude Opus 4.8 (AU)', 1_000_000, 128_000, true, true, 5.5, 27.5, 0.55, 6.875, 'strictMode' => true],
        'au.anthropic.claude-opus-5' => ['Claude Opus 5 (AU)', 1_000_000, 128_000, true, true, 5.5, 27.5, 0.55, 6.875, 'strictMode' => true],
        'au.anthropic.claude-opus-5-5' => ['Claude Opus 5.5 (AU)', 1_000_000, 128_000, true, true, 4.4, 22.0, 0.22, 5.5, 'strictMode' => true, 'noThinkingToggle' => true],
        'au.anthropic.claude-sonnet-4-5-20250929-v1:0' => ['Claude Sonnet 4.5 (AU)', 200_000, 64_000, true, true, 3.3, 16.5, 0.33, 4.125, 'strictMode' => true],
        'au.anthropic.claude-sonnet-4-6' => ['AU Anthropic Claude Sonnet 4.6', 1_000_000, 128_000, true, true, 3.3, 16.5, 0.33, 4.125, 'strictMode' => true],
        'au.anthropic.claude-sonnet-5' => ['Claude Sonnet 5 (AU)', 1_000_000, 128_000, true, true, 2.2, 11.0, 0.22, 2.75, 'strictMode' => true],
        'au.anthropic.claude-sonnet-5-5' => ['Claude Sonnet 5.5 (AU)', 1_000_000, 128_000, true, true, 2.2, 11.0, 0.11, 2.75, 'strictMode' => true, 'noThinkingToggle' => true],
        'ca.amazon.nova-lite-v1:0' => ['Nova Lite (CA)', 300_000, 10_000, false, true, 0.064, 0.256, 0.016, 0.064],
        'ca.anthropic.claude-haiku-5-5' => ['Claude Haiku 5.5 (Canada)', 1_000_000, 128_000, true, true, 0.11, 0.55, 0.011, 0.1375, 'tiers' => [[100_000, 0.55, 2.75, 0.055, 0.6875]], 'strictMode' => true],
        'ca.anthropic.claude-sonnet-5-5' => ['Claude Sonnet 5.5 (Canada)', 1_000_000, 128_000, true, true, 2.2, 11.0, 0.11, 2.75, 'strictMode' => true, 'noThinkingToggle' => true],
        'deepseek.v3-v1:0' => ['DeepSeek-V3.1', 163_840, 81_920, true, false, 0.58, 1.68, 0.0, 0.0, 'strictMode' => true],
        'deepseek.v3.2' => ['DeepSeek V3.2', 163_840, 81_920, true, false, 0.62, 1.85, 0.0, 0.0, 'strictMode' => true],
        'eu.amazon.nova-2-lite-v1:0' => ['Nova 2 Lite (EU)', 1_000_000, 65_535, true, true, 0.374, 3.157, 0.0935, 0.374],
        'eu.amazon.nova-lite-v1:0' => ['Nova Lite (EU)', 300_000, 10_000, false, true, 0.069, 0.276, 0.01725, 0.069],
        'eu.amazon.nova-micro-v1:0' => ['Nova Micro (EU)', 128_000, 10_000, false, false, 0.04, 0.16, 0.01, 0.04],
        'eu.amazon.nova-pro-v1:0' => ['Nova Pro (EU)', 300_000, 10_000, false, true, 0.92, 3.68, 0.23, 0.92],
        'eu.anthropic.claude-fable-5-2' => ['Claude Fable 5.2 (EU)', 1_000_000, 128_000, true, true, 8.8, 44.0, 0.22, 11.0, 'strictMode' => true, 'noThinkingToggle' => true],
        'eu.anthropic.claude-haiku-4-5-20251001-v1:0' => ['Claude Haiku 4.5 (EU)', 200_000, 64_000, true, true, 1.1, 5.5, 0.11, 1.375, 'strictMode' => true],
        'eu.anthropic.claude-haiku-5-5' => ['Claude Haiku 5.5 (EU)', 1_000_000, 128_000, true, true, 0.11, 0.55, 0.011, 0.1375, 'tiers' => [[100_000, 0.55, 2.75, 0.055, 0.6875]], 'strictMode' => true],
        'eu.anthropic.claude-opus-4-5-20251101-v1:0' => ['Claude Opus 4.5 (EU)', 200_000, 64_000, true, true, 5.5, 27.5, 0.55, 6.875, 'strictMode' => true],
        'eu.anthropic.claude-opus-4-6-v1' => ['Claude Opus 4.6 (EU)', 1_000_000, 128_000, true, true, 5.5, 27.5, 0.55, 6.875, 'strictMode' => true],
        'eu.anthropic.claude-opus-4-7' => ['Claude Opus 4.7 (EU)', 1_000_000, 128_000, true, true, 5.5, 27.5, 0.55, 6.875, 'strictMode' => true],
        'eu.anthropic.claude-opus-4-8' => ['Claude Opus 4.8 (EU)', 1_000_000, 128_000, true, true, 5.5, 27.5, 0.55, 6.875, 'strictMode' => true],
        'eu.anthropic.claude-opus-5' => ['Claude Opus 5 (EU)', 1_000_000, 128_000, true, true, 5.5, 27.5, 0.55, 6.875, 'strictMode' => true],
        'eu.anthropic.claude-opus-5-5' => ['Claude Opus 5.5 (EU)', 1_000_000, 128_000, true, true, 4.4, 22.0, 0.22, 5.5, 'strictMode' => true, 'noThinkingToggle' => true],
        'eu.anthropic.claude-sonnet-4-5-20250929-v1:0' => ['Claude Sonnet 4.5 (EU)', 200_000, 64_000, true, true, 3.3, 16.5, 0.33, 4.125, 'strictMode' => true],
        'eu.anthropic.claude-sonnet-4-6' => ['Claude Sonnet 4.6 (EU)', 1_000_000, 128_000, true, true, 3.3, 16.5, 0.33, 4.125, 'strictMode' => true],
        'eu.anthropic.claude-sonnet-5' => ['Claude Sonnet 5 (EU)', 1_000_000, 128_000, true, true, 2.2, 11.0, 0.22, 2.75, 'strictMode' => true],
        'eu.anthropic.claude-sonnet-5-5' => ['Claude Sonnet 5.5 (EU)', 1_000_000, 128_000, true, true, 2.2, 11.0, 0.11, 2.75, 'strictMode' => true, 'noThinkingToggle' => true],
        'eu.mistral.pixtral-large-2502-v1:0' => ['Pixtral Large (25.02) (EU)', 131_072, 131_072, false, true, 2.0, 6.0, 0.0, 0.0],
        'global.amazon.ergo-1.0' => ['Ergo 1.0 (Global)', 1_048_576, 131_072, true, false, 1.0, 3.0, 0.03, 1.25, 'strictMode' => true],
        'global.amazon.nova-2-lite-v1:0' => ['Nova 2 Lite (Global)', 1_000_000, 65_535, true, true, 0.3, 2.5, 0.075, 0.0],
        'global.anthropic.claude-fable-5' => ['Claude Fable 5 (Global)', 1_000_000, 128_000, true, true, 10.0, 50.0, 1.0, 12.5, 'strictMode' => true, 'noThinkingToggle' => true],
        'global.anthropic.claude-fable-5-1' => ['Claude Fable 5.1 (Global)', 1_000_000, 128_000, true, true, 10.0, 50.0, 0.25, 12.5, 'strictMode' => true, 'noThinkingToggle' => true],
        'global.anthropic.claude-fable-5-2' => ['Claude Fable 5.2 (Global)', 1_000_000, 128_000, true, true, 8.0, 40.0, 0.2, 10.0, 'strictMode' => true, 'noThinkingToggle' => true],
        'global.anthropic.claude-haiku-4-5-20251001-v1:0' => ['Claude Haiku 4.5 (Global)', 200_000, 64_000, true, true, 1.0, 5.0, 0.1, 1.25, 'strictMode' => true],
        'global.anthropic.claude-haiku-5-5' => ['Claude Haiku 5.5 (Global)', 1_000_000, 128_000, true, true, 0.1, 0.5, 0.01, 0.125, 'tiers' => [[100_000, 0.5, 2.5, 0.05, 0.625]], 'strictMode' => true],
        'global.anthropic.claude-opus-4-5-20251101-v1:0' => ['Claude Opus 4.5 (Global)', 200_000, 64_000, true, true, 5.0, 25.0, 0.5, 6.25, 'strictMode' => true],
        'global.anthropic.claude-opus-4-6-v1' => ['Claude Opus 4.6 (Global)', 1_000_000, 128_000, true, true, 5.0, 25.0, 0.5, 6.25, 'strictMode' => true],
        'global.anthropic.claude-opus-4-7' => ['Claude Opus 4.7 (Global)', 1_000_000, 128_000, true, true, 5.0, 25.0, 0.5, 6.25, 'strictMode' => true],
        'global.anthropic.claude-opus-4-8' => ['Claude Opus 4.8 (Global)', 1_000_000, 128_000, true, true, 5.0, 25.0, 0.5, 6.25, 'strictMode' => true],
        'global.anthropic.claude-opus-5' => ['Claude Opus 5 (Global)', 1_000_000, 128_000, true, true, 5.0, 25.0, 0.5, 6.25, 'strictMode' => true],
        'global.anthropic.claude-opus-5-5' => ['Claude Opus 5.5 (Global)', 1_000_000, 128_000, true, true, 4.0, 20.0, 0.2, 5.0, 'strictMode' => true, 'noThinkingToggle' => true],
        'global.anthropic.claude-opus-5-6' => ['Claude Opus 5.6 (Global)', 1_000_000, 128_000, true, true, 4.0, 20.0, 0.2, 5.0, 'strictMode' => true, 'noThinkingToggle' => true],
        'global.anthropic.claude-sonnet-4-5-20250929-v1:0' => ['Claude Sonnet 4.5 (Global)', 200_000, 64_000, true, true, 3.0, 15.0, 0.3, 3.75, 'strictMode' => true],
        'global.anthropic.claude-sonnet-4-6' => ['Claude Sonnet 4.6 (Global)', 1_000_000, 128_000, true, true, 3.0, 15.0, 0.3, 3.75, 'strictMode' => true],
        'global.anthropic.claude-sonnet-5' => ['Claude Sonnet 5 (Global)', 1_000_000, 128_000, true, true, 2.0, 10.0, 0.2, 2.5, 'strictMode' => true],
        'global.anthropic.claude-sonnet-5-5' => ['Claude Sonnet 5.5 (Global)', 1_000_000, 128_000, true, true, 2.0, 10.0, 0.1, 2.5, 'strictMode' => true, 'noThinkingToggle' => true],
        'global.anthropic.claude-sonnet-5-6' => ['Claude Sonnet 5.6 (Global)', 1_000_000, 128_000, true, true, 2.0, 10.0, 0.1, 2.5, 'strictMode' => true, 'noThinkingToggle' => true],
        'global.moonshotai.kimi-k3' => ['Kimi K3 (Global)', 1_048_576, 128_000, true, true, 3.0, 15.0, 0.3, 3.75, 'strictMode' => true],
        'global.moonshotai.kimi-k3.1' => ['Kimi K3.1 Pro Highspeed (Global)', 1_048_576, 1_048_576, true, true, 4.0, 20.0, 0.2, 5.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'strictMode' => true],
        'global.moonshotai.kimi-k3.2-flash' => ['Kimi K3.2 Flash (Global)', 1_048_576, 1_048_576, true, true, 0.36, 1.44, 0.0072, 0.54, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'strictMode' => true],
        'global.openai.gpt-5.6-luna' => ['GPT-5.6 Luna (Global)', 1_050_000, 128_000, true, true, 0.2, 1.2, 0.02, 0.25, 'tiers' => [[272_000, 0.4, 1.8, 0.04, 0.5]], 'strictMode' => true],
        'global.openai.gpt-5.6-sol' => ['GPT-5.6 Sol (Global)', 1_050_000, 128_000, true, true, 5.0, 30.0, 0.5, 6.25, 'tiers' => [[272_000, 10.0, 45.0, 1.0, 12.5]], 'strictMode' => true],
        'global.openai.gpt-5.6-terra' => ['GPT-5.6 Terra (Global)', 1_050_000, 128_000, true, true, 2.0, 12.0, 0.2, 2.5, 'tiers' => [[272_000, 4.0, 18.0, 0.4, 5.0]], 'strictMode' => true],
        'global.openai.gpt-6-astra' => ['GPT-6 Astra (Global)', 1_050_000, 128_000, true, true, 10.0, 50.0, 1.0, 12.5, 'tiers' => [[272_000, 20.0, 75.0, 2.0, 25.0]], 'strictMode' => true],
        'global.openai.gpt-6-luna' => ['GPT-6 Luna (Global)', 1_050_000, 128_000, true, true, 0.1, 0.5, 0.01, 0.125, 'tiers' => [[272_000, 0.2, 0.75, 0.02, 0.25]], 'strictMode' => true],
        'global.openai.gpt-6-sol' => ['GPT-6 Sol (Global)', 1_050_000, 128_000, true, true, 2.0, 10.0, 0.2, 2.5, 'tiers' => [[272_000, 4.0, 15.0, 0.4, 5.0]], 'strictMode' => true],
        'global.openai.gpt-6.1-sol' => ['GPT-6.1 Sol (Global)', 1_050_000, 128_000, true, true, 2.0, 10.0, 0.1, 2.5, 'tiers' => [[272_000, 4.0, 15.0, 0.2, 5.0]], 'strictMode' => true],
        'global.openai.gpt-6.1-terra' => ['GPT-6.1 Terra (Global)', 1_050_000, 128_000, true, true, 1.0, 5.0, 0.05, 1.25, 'tiers' => [[272_000, 2.0, 7.5, 0.1, 2.5]], 'strictMode' => true],
        'global.openai.gpt-6.2-astra' => ['GPT-6.2 Astra (Global)', 1_050_000, 128_000, true, true, 8.0, 40.0, 0.4, 10.0, 'tiers' => [[272_000, 16.0, 60.0, 0.8, 20.0]], 'strictMode' => true],
        'global.openai.gpt-6.2-sol' => ['GPT-6.2 Sol (Global)', 1_050_000, 128_000, true, true, 2.0, 10.0, 0.1, 2.5, 'tiers' => [[272_000, 4.0, 15.0, 0.2, 5.0]], 'strictMode' => true],
        'global.openai.gpt-6.3-astra' => ['GPT-6.3 Astra (Global)', 1_050_000, 128_000, true, true, 8.0, 40.0, 0.4, 10.0, 'tiers' => [[272_000, 16.0, 60.0, 0.8, 20.0]], 'strictMode' => true],
        'global.xai.grok-4.6' => ['Grok 4.6 (Global)', 500_000, 500_000, true, true, 2.0, 6.0, 0.5, 0.0],
        'global.xai.grok-4.7' => ['Grok 4.7 (Global)', 524_288, 524_288, true, true, 2.0, 6.0, 0.5, 0.0, 'strictMode' => true],
        'global.zai.glm-5.3' => ['GLM-5.3 (Global)', 1_000_000, 128_000, true, false, 1.68, 5.28, 0.312, 2.1, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'strictMode' => true],
        'global.zai.glm-5.4' => ['GLM-5.4 (Global)', 1_000_000, 131_072, true, true, 1.4, 4.4, 0.26, 1.75, 'strictMode' => true],
        'google.gemma-4-26b-a4b' => ['Gemma 4 26B A4B IT', 262_144, 32_768, true, true, 0.13, 0.4, 0.0, 0.0, 'strictMode' => true],
        'google.gemma-4-31b' => ['Gemma 4 31B IT', 262_144, 32_768, true, true, 0.14, 0.4, 0.0, 0.0, 'strictMode' => true],
        'google.gemma-4-e2b' => ['Gemma 4 E2B IT', 131_072, 8_192, true, true, 0.04, 0.08, 0.0, 0.0, 'strictMode' => true],
        'in.anthropic.claude-haiku-4-5-20251001-v1:0' => ['Claude Haiku 4.5 (India)', 200_000, 64_000, true, true, 1.1, 5.5, 0.11, 1.375, 'strictMode' => true],
        'in.anthropic.claude-haiku-5-5' => ['Claude Haiku 5.5 (India)', 1_000_000, 128_000, true, true, 0.11, 0.55, 0.011, 0.1375, 'tiers' => [[100_000, 0.55, 2.75, 0.055, 0.6875]], 'strictMode' => true],
        'in.anthropic.claude-opus-5' => ['Claude Opus 5 (India)', 1_000_000, 128_000, true, true, 5.5, 27.5, 0.55, 6.875, 'strictMode' => true],
        'in.anthropic.claude-sonnet-5' => ['Claude Sonnet 5 (India)', 1_000_000, 128_000, true, true, 2.2, 11.0, 0.22, 2.75, 'strictMode' => true],
        'in.anthropic.claude-sonnet-5-6' => ['Claude Sonnet 5.6 (India)', 1_000_000, 128_000, true, true, 2.2, 11.0, 0.11, 2.75, 'strictMode' => true, 'noThinkingToggle' => true],
        'in.moonshotai.kimi-k3' => ['Kimi K3 (India)', 1_048_576, 128_000, true, true, 3.3, 16.5, 0.33, 4.125, 'strictMode' => true],
        'in.moonshotai.kimi-k3.1' => ['Kimi K3.1 Pro Highspeed (India)', 1_048_576, 1_048_576, true, true, 4.4, 22.0, 0.22, 5.5, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'strictMode' => true],
        'in.openai.gpt-5.6-luna' => ['GPT-5.6 Luna (India)', 1_050_000, 128_000, true, true, 0.22, 1.32, 0.022, 0.275, 'tiers' => [[272_000, 0.44, 1.98, 0.044, 0.55]], 'strictMode' => true],
        'in.openai.gpt-5.6-terra' => ['GPT-5.6 Terra (India)', 1_050_000, 128_000, true, true, 2.2, 13.2, 0.22, 2.75, 'tiers' => [[272_000, 4.4, 19.8, 0.44, 5.5]], 'strictMode' => true],
        'jp.amazon.nova-2-lite-v1:0' => ['Nova 2 Lite (JP)', 1_000_000, 65_535, true, true, 0.396, 3.311, 0.099, 0.396],
        'jp.anthropic.claude-haiku-4-5-20251001-v1:0' => ['Claude Haiku 4.5 (JP)', 200_000, 64_000, true, true, 1.1, 5.5, 0.11, 1.375, 'strictMode' => true],
        'jp.anthropic.claude-haiku-5-5' => ['Claude Haiku 5.5 (JP)', 1_000_000, 128_000, true, true, 0.11, 0.55, 0.011, 0.1375, 'tiers' => [[100_000, 0.55, 2.75, 0.055, 0.6875]], 'strictMode' => true],
        'jp.anthropic.claude-opus-4-7' => ['Claude Opus 4.7 (JP)', 1_000_000, 128_000, true, true, 5.5, 27.5, 0.55, 6.875, 'strictMode' => true],
        'jp.anthropic.claude-opus-4-8' => ['Claude Opus 4.8 (JP)', 1_000_000, 128_000, true, true, 5.5, 27.5, 0.55, 6.875, 'strictMode' => true],
        'jp.anthropic.claude-opus-5-5' => ['Claude Opus 5.5 (JP)', 1_000_000, 128_000, true, true, 4.4, 22.0, 0.22, 5.5, 'strictMode' => true, 'noThinkingToggle' => true],
        'jp.anthropic.claude-sonnet-4-5-20250929-v1:0' => ['Claude Sonnet 4.5 (JP)', 200_000, 64_000, true, true, 3.3, 16.5, 0.33, 4.125, 'strictMode' => true],
        'jp.anthropic.claude-sonnet-4-6' => ['Claude Sonnet 4.6 (JP)', 1_000_000, 128_000, true, true, 3.3, 16.5, 0.33, 4.125, 'strictMode' => true],
        'jp.anthropic.claude-sonnet-5-5' => ['Claude Sonnet 5.5 (JP)', 1_000_000, 128_000, true, true, 2.2, 11.0, 0.11, 2.75, 'strictMode' => true, 'noThinkingToggle' => true],
        'meta.llama3-1-70b-instruct-v1:0' => ['Llama 3.1 70B Instruct', 128_000, 4_096, false, false, 0.72, 0.72, 0.0, 0.0],
        'meta.llama3-1-8b-instruct-v1:0' => ['Llama 3.1 8B Instruct', 128_000, 4_096, false, false, 0.22, 0.22, 0.0, 0.0],
        'meta.llama3-3-70b-instruct-v1:0' => ['Llama 3.3 70B Instruct', 128_000, 4_096, false, false, 0.72, 0.72, 0.0, 0.0],
        'meta.llama4-maverick-17b-instruct-v1:0' => ['Llama 4 Maverick 17B Instruct', 1_000_000, 8_192, false, true, 0.24, 0.97, 0.0, 0.0],
        'meta.llama4-scout-17b-instruct-v1:0' => ['Llama 4 Scout 17B Instruct', 10_000_000, 8_192, false, true, 0.17, 0.66, 0.0, 0.0],
        'minimax.minimax-m2' => ['MiniMax-M2', 204_608, 128_000, true, false, 0.3, 1.2, 0.0, 0.0, 'strictMode' => true],
        'minimax.minimax-m2.1' => ['MiniMax-M2.1', 196_608, 131_072, true, false, 0.3, 1.2, 0.0, 0.0, 'strictMode' => true],
        'minimax.minimax-m2.5' => ['MiniMax-M2.5', 196_608, 98_304, true, false, 0.3, 1.2, 0.0, 0.0, 'strictMode' => true],
        'mistral.devstral-2-123b' => ['Devstral 2 123B', 262_144, 8_192, false, false, 0.4, 2.0, 0.0, 0.0, 'strictMode' => true],
        'mistral.magistral-small-2509' => ['Magistral Small 1.2', 128_000, 40_000, true, true, 0.5, 1.5, 0.0, 0.0, 'strictMode' => true],
        'mistral.ministral-3-14b-instruct' => ['Ministral 14B 3.0', 128_000, 4_096, false, true, 0.2, 0.2, 0.0, 0.0, 'strictMode' => true],
        'mistral.ministral-3-3b-instruct' => ['Ministral 3 3B', 256_000, 8_192, false, true, 0.1, 0.1, 0.0, 0.0, 'strictMode' => true],
        'mistral.ministral-3-8b-instruct' => ['Ministral 3 8B', 128_000, 4_096, false, true, 0.15, 0.15, 0.0, 0.0, 'strictMode' => true],
        'mistral.mistral-large-3-675b-instruct' => ['Mistral Large 3', 262_144, 8_192, false, true, 0.5, 1.5, 0.0, 0.0, 'strictMode' => true],
        'mistral.pixtral-large-2502-v1:0' => ['Pixtral Large (25.02)', 131_072, 131_072, false, true, 2.0, 6.0, 0.0, 0.0],
        'mistral.voxtral-mini-3b-2507' => ['Voxtral Mini 3B 2507', 32_768, 4_096, false, false, 0.04, 0.04, 0.0, 0.0, 'strictMode' => true],
        'mistral.voxtral-small-24b-2507' => ['Voxtral Small 24B 2507', 32_768, 8_192, false, false, 0.1, 0.3, 0.0, 0.0, 'strictMode' => true],
        'moonshot.kimi-k2-thinking' => ['Kimi K2 Thinking', 262_144, 16_000, true, false, 0.6, 2.5, 0.0, 0.0, 'strictMode' => true],
        'moonshotai.kimi-k2.5' => ['Kimi K2.5', 262_144, 16_384, true, true, 0.6, 3.0, 0.0, 0.0, 'strictMode' => true],
        'nvidia.nemotron-nano-12b-v2' => ['NVIDIA Nemotron Nano 12B v2 VL BF16', 131_072, 8_192, false, true, 0.2, 0.6, 0.0, 0.0, 'strictMode' => true],
        'nvidia.nemotron-nano-3-30b' => ['NVIDIA Nemotron Nano 3 30B', 262_144, 8_192, true, false, 0.06, 0.24, 0.0, 0.0, 'strictMode' => true],
        'nvidia.nemotron-nano-9b-v2' => ['NVIDIA Nemotron Nano 9B v2', 131_072, 8_192, false, false, 0.06, 0.23, 0.0, 0.0, 'strictMode' => true],
        'nvidia.nemotron-super-3-120b' => ['NVIDIA Nemotron 3 Super 120B A12B', 262_144, 131_072, true, false, 0.15, 0.65, 0.0, 0.0, 'strictMode' => true],
        'openai.gpt-5.4' => ['GPT-5.4', 1_050_000, 128_000, true, true, 2.75, 16.5, 0.275, 0.0, 'strictMode' => true],
        'openai.gpt-5.5' => ['GPT-5.5', 1_050_000, 128_000, true, true, 5.5, 33.0, 0.55, 0.0, 'strictMode' => true],
        'openai.gpt-5.6-luna' => ['GPT-5.6 Luna', 1_050_000, 128_000, true, true, 0.22, 1.32, 0.022, 0.275, 'tiers' => [[272_000, 0.44, 1.98, 0.044, 0.55]], 'strictMode' => true],
        'openai.gpt-5.6-sol' => ['GPT-5.6 Sol', 1_050_000, 128_000, true, true, 5.5, 33.0, 0.55, 6.875, 'tiers' => [[272_000, 11.0, 49.5, 1.1, 13.75]], 'strictMode' => true],
        'openai.gpt-5.6-terra' => ['GPT-5.6 Terra', 1_050_000, 128_000, true, true, 2.2, 13.2, 0.22, 2.75, 'tiers' => [[272_000, 4.4, 19.8, 0.44, 5.5]], 'strictMode' => true],
        'openai.gpt-6-astra' => ['GPT-6 Astra', 1_050_000, 128_000, true, true, 11.0, 55.0, 1.1, 13.75, 'tiers' => [[272_000, 22.0, 82.5, 2.2, 27.5]], 'strictMode' => true],
        'openai.gpt-6-luna' => ['GPT-6 Luna', 1_050_000, 128_000, true, true, 0.11, 0.55, 0.011, 0.1375, 'tiers' => [[272_000, 0.22, 0.825, 0.022, 0.275]], 'strictMode' => true],
        'openai.gpt-6-sol' => ['GPT-6 Sol', 1_050_000, 128_000, true, true, 2.2, 11.0, 0.22, 2.75, 'tiers' => [[272_000, 4.4, 16.5, 0.44, 5.5]], 'strictMode' => true],
        'openai.gpt-6.1-sol' => ['GPT-6.1 Sol', 1_050_000, 128_000, true, true, 2.2, 11.0, 0.11, 2.75, 'tiers' => [[272_000, 4.4, 16.5, 0.22, 5.5]], 'strictMode' => true],
        'openai.gpt-6.1-terra' => ['GPT-6.1 Terra', 1_050_000, 128_000, true, true, 1.1, 5.5, 0.055, 1.375, 'tiers' => [[272_000, 2.2, 8.25, 0.11, 2.75]], 'strictMode' => true],
        'openai.gpt-6.2-astra' => ['GPT-6.2 Astra', 1_050_000, 128_000, true, true, 8.8, 44.0, 0.44, 11.0, 'tiers' => [[272_000, 17.6, 66.0, 0.88, 22.0]], 'strictMode' => true],
        'openai.gpt-6.2-sol' => ['GPT-6.2 Sol', 1_050_000, 128_000, true, true, 2.2, 11.0, 0.11, 2.75, 'tiers' => [[272_000, 4.4, 16.5, 0.22, 5.5]], 'strictMode' => true],
        'openai.gpt-6.3-astra' => ['GPT-6.3 Astra', 1_050_000, 128_000, true, true, 8.8, 44.0, 0.44, 11.0, 'tiers' => [[272_000, 17.6, 66.0, 0.88, 22.0]], 'strictMode' => true],
        'openai.gpt-oss-120b' => ['gpt-oss-120b', 131_072, 131_072, true, false, 0.15, 0.6, 0.0, 0.0, 'strictMode' => true],
        'openai.gpt-oss-120b-1:0' => ['gpt-oss-120b', 131_072, 128_000, true, false, 0.15, 0.6, 0.0, 0.0, 'strictMode' => true],
        'openai.gpt-oss-20b' => ['gpt-oss-20b', 131_072, 131_072, true, false, 0.07, 0.3, 0.0, 0.0, 'strictMode' => true],
        'openai.gpt-oss-20b-1:0' => ['gpt-oss-20b', 131_072, 128_000, true, false, 0.07, 0.3, 0.0, 0.0, 'strictMode' => true],
        'openai.gpt-oss-safeguard-120b' => ['GPT OSS Safeguard 120B', 128_000, 16_384, true, false, 0.15, 0.6, 0.0, 0.0, 'strictMode' => true],
        'openai.gpt-oss-safeguard-20b' => ['GPT OSS Safeguard 20B', 128_000, 16_384, true, false, 0.07, 0.2, 0.0, 0.0, 'strictMode' => true],
        'qwen.qwen3-235b-a22b-2507-v1:0' => ['Qwen3 235B-A22B Instruct 2507', 262_144, 131_072, false, false, 0.22, 0.88, 0.0, 0.0, 'strictMode' => true],
        'qwen.qwen3-32b-v1:0' => ['Qwen3 32B', 32_768, 16_384, true, false, 0.15, 0.6, 0.0, 0.0, 'strictMode' => true],
        'qwen.qwen3-coder-30b-a3b-v1:0' => ['Qwen3-Coder 30B-A3B Instruct', 262_144, 131_072, false, false, 0.15, 0.6, 0.0, 0.0, 'strictMode' => true],
        'qwen.qwen3-coder-480b-a35b-v1:0' => ['Qwen3-Coder 480B-A35B Instruct', 131_072, 65_536, false, false, 0.45, 1.8, 0.0, 0.0, 'strictMode' => true],
        'qwen.qwen3-coder-next' => ['Qwen3 Coder Next', 262_144, 65_536, false, false, 0.5, 1.2, 0.0, 0.0, 'strictMode' => true],
        'qwen.qwen3-next-80b-a3b' => ['Qwen3-Next 80B-A3B Instruct', 262_144, 262_000, false, false, 0.15, 1.2, 0.0, 0.0, 'strictMode' => true],
        'qwen.qwen3-vl-235b-a22b' => ['Qwen3 VL 235B A22B Instruct', 262_144, 262_000, false, true, 0.53, 2.66, 0.0, 0.0, 'strictMode' => true],
        'us-gov.openai.gpt-oss-120b-1:0' => ['gpt-oss-120b (GovCloud)', 128_000, 16_384, true, false, 0.18, 0.72, 0.0, 0.0, 'strictMode' => true],
        'us-gov.openai.gpt-oss-20b-1:0' => ['gpt-oss-20b (GovCloud)', 128_000, 16_384, true, false, 0.084, 0.36, 0.0, 0.0, 'strictMode' => true],
        'us.amazon.ergo-1.0' => ['Ergo 1.0 (US)', 1_048_576, 131_072, true, false, 1.1, 3.3, 0.033, 1.375, 'strictMode' => true],
        'us.amazon.nova-2-lite-v1:0' => ['Nova 2 Lite (US)', 1_000_000, 65_535, true, true, 0.33, 2.75, 0.0825, 0.0],
        'us.amazon.nova-lite-v1:0' => ['Nova Lite (US)', 300_000, 10_000, false, true, 0.06, 0.24, 0.015, 0.0],
        'us.amazon.nova-micro-v1:0' => ['Nova Micro (US)', 128_000, 10_000, false, false, 0.035, 0.14, 0.00875, 0.0],
        'us.amazon.nova-pro-v1:0' => ['Nova Pro (US)', 300_000, 10_000, false, true, 0.8, 3.2, 0.2, 0.0],
        'us.anthropic.claude-fable-5' => ['Claude Fable 5 (US)', 1_000_000, 128_000, true, true, 11.0, 55.0, 1.1, 13.75, 'strictMode' => true, 'noThinkingToggle' => true],
        'us.anthropic.claude-fable-5-1' => ['Claude Fable 5.1 (US)', 1_000_000, 128_000, true, true, 11.0, 55.0, 0.275, 13.75, 'strictMode' => true, 'noThinkingToggle' => true],
        'us.anthropic.claude-fable-5-2' => ['Claude Fable 5.2 (US)', 1_000_000, 128_000, true, true, 8.8, 44.0, 0.22, 11.0, 'strictMode' => true, 'noThinkingToggle' => true],
        'us.anthropic.claude-haiku-4-5-20251001-v1:0' => ['Claude Haiku 4.5 (US)', 200_000, 64_000, true, true, 1.1, 5.5, 0.11, 1.375, 'strictMode' => true],
        'us.anthropic.claude-haiku-5-5' => ['Claude Haiku 5.5 (US)', 1_000_000, 128_000, true, true, 0.11, 0.55, 0.011, 0.1375, 'tiers' => [[100_000, 0.55, 2.75, 0.055, 0.6875]], 'strictMode' => true],
        'us.anthropic.claude-opus-4-1-20250805-v1:0' => ['Claude Opus 4.1 (US)', 200_000, 32_000, true, true, 15.0, 75.0, 1.5, 18.75],
        'us.anthropic.claude-opus-4-5-20251101-v1:0' => ['Claude Opus 4.5 (US)', 200_000, 64_000, true, true, 5.5, 27.5, 0.55, 6.875, 'strictMode' => true],
        'us.anthropic.claude-opus-4-6-v1' => ['Claude Opus 4.6 (US)', 1_000_000, 128_000, true, true, 5.5, 27.5, 0.55, 6.875, 'strictMode' => true],
        'us.anthropic.claude-opus-4-7' => ['Claude Opus 4.7 (US)', 1_000_000, 128_000, true, true, 5.5, 27.5, 0.55, 6.875, 'strictMode' => true],
        'us.anthropic.claude-opus-4-8' => ['Claude Opus 4.8 (US)', 1_000_000, 128_000, true, true, 5.5, 27.5, 0.55, 6.875, 'strictMode' => true],
        'us.anthropic.claude-opus-5' => ['Claude Opus 5 (US)', 1_000_000, 128_000, true, true, 5.5, 27.5, 0.55, 6.875, 'strictMode' => true],
        'us.anthropic.claude-opus-5-5' => ['Claude Opus 5.5 (US)', 1_000_000, 128_000, true, true, 4.4, 22.0, 0.22, 5.5, 'strictMode' => true, 'noThinkingToggle' => true],
        'us.anthropic.claude-opus-5-6' => ['Claude Opus 5.6 (US)', 1_000_000, 128_000, true, true, 4.4, 22.0, 0.22, 5.5, 'strictMode' => true, 'noThinkingToggle' => true],
        'us.anthropic.claude-sonnet-4-5-20250929-v1:0' => ['Claude Sonnet 4.5 (US)', 200_000, 64_000, true, true, 3.3, 16.5, 0.33, 4.125, 'strictMode' => true],
        'us.anthropic.claude-sonnet-4-6' => ['Claude Sonnet 4.6 (US)', 1_000_000, 128_000, true, true, 3.3, 16.5, 0.33, 4.125, 'strictMode' => true],
        'us.anthropic.claude-sonnet-5' => ['Claude Sonnet 5 (US)', 1_000_000, 128_000, true, true, 2.2, 11.0, 0.22, 2.75, 'strictMode' => true],
        'us.anthropic.claude-sonnet-5-5' => ['Claude Sonnet 5.5 (US)', 1_000_000, 128_000, true, true, 2.2, 11.0, 0.11, 2.75, 'strictMode' => true, 'noThinkingToggle' => true],
        'us.anthropic.claude-sonnet-5-6' => ['Claude Sonnet 5.6 (US)', 1_000_000, 128_000, true, true, 2.2, 11.0, 0.11, 2.75, 'strictMode' => true, 'noThinkingToggle' => true],
        'us.meta.llama3-1-70b-instruct-v1:0' => ['Llama 3.1 70B Instruct (US)', 128_000, 4_096, false, false, 0.72, 0.72, 0.0, 0.0],
        'us.meta.llama3-1-8b-instruct-v1:0' => ['Llama 3.1 8B Instruct (US)', 128_000, 4_096, false, false, 0.22, 0.22, 0.0, 0.0],
        'us.meta.llama3-3-70b-instruct-v1:0' => ['Llama 3.3 70B Instruct (US)', 128_000, 4_096, false, false, 0.72, 0.72, 0.0, 0.0],
        'us.meta.llama4-maverick-17b-instruct-v1:0' => ['Llama 4 Maverick 17B Instruct (US)', 1_000_000, 8_192, false, true, 0.24, 0.97, 0.0, 0.0],
        'us.meta.llama4-scout-17b-instruct-v1:0' => ['Llama 4 Scout 17B Instruct (US)', 10_000_000, 8_192, false, true, 0.17, 0.66, 0.0, 0.0],
        'us.mistral.pixtral-large-2502-v1:0' => ['Pixtral Large (25.02) (US)', 131_072, 131_072, false, true, 2.0, 6.0, 0.0, 0.0],
        'us.moonshotai.kimi-k3' => ['Kimi K3 (US)', 1_048_576, 128_000, true, true, 3.3, 16.5, 0.33, 4.125, 'strictMode' => true],
        'us.moonshotai.kimi-k3.1' => ['Kimi K3.1 Pro Highspeed (US)', 1_048_576, 1_048_576, true, true, 4.4, 22.0, 0.22, 5.5, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'strictMode' => true],
        'us.moonshotai.kimi-k3.2-flash' => ['Kimi K3.2 Flash (US)', 1_048_576, 1_048_576, true, true, 0.396, 1.584, 0.00792, 0.594, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'strictMode' => true],
        'us.openai.gpt-5.4' => ['GPT-5.4 (US)', 1_050_000, 128_000, true, true, 2.75, 16.5, 0.275, 0.0, 'strictMode' => true],
        'us.openai.gpt-5.5' => ['GPT-5.5 (US)', 1_050_000, 128_000, true, true, 5.5, 33.0, 0.55, 0.0, 'strictMode' => true],
        'us.openai.gpt-5.6-luna' => ['GPT-5.6 Luna (US)', 1_050_000, 128_000, true, true, 0.22, 1.32, 0.022, 0.275, 'tiers' => [[272_000, 0.44, 1.98, 0.044, 0.55]], 'strictMode' => true],
        'us.openai.gpt-5.6-sol' => ['GPT-5.6 Sol (US)', 1_050_000, 128_000, true, true, 5.5, 33.0, 0.55, 6.875, 'tiers' => [[272_000, 11.0, 49.5, 1.1, 13.75]], 'strictMode' => true],
        'us.openai.gpt-5.6-terra' => ['GPT-5.6 Terra (US)', 1_050_000, 128_000, true, true, 2.2, 13.2, 0.22, 2.75, 'tiers' => [[272_000, 4.4, 19.8, 0.44, 5.5]], 'strictMode' => true],
        'us.openai.gpt-6-astra' => ['GPT-6 Astra (US)', 1_050_000, 128_000, true, true, 11.0, 55.0, 1.1, 13.75, 'tiers' => [[272_000, 22.0, 82.5, 2.2, 27.5]], 'strictMode' => true],
        'us.openai.gpt-6-luna' => ['GPT-6 Luna (US)', 1_050_000, 128_000, true, true, 0.11, 0.55, 0.011, 0.1375, 'tiers' => [[272_000, 0.22, 0.825, 0.022, 0.275]], 'strictMode' => true],
        'us.openai.gpt-6-sol' => ['GPT-6 Sol (US)', 1_050_000, 128_000, true, true, 2.2, 11.0, 0.22, 2.75, 'tiers' => [[272_000, 4.4, 16.5, 0.44, 5.5]], 'strictMode' => true],
        'us.openai.gpt-6.1-sol' => ['GPT-6.1 Sol (US)', 1_050_000, 128_000, true, true, 2.2, 11.0, 0.11, 2.75, 'tiers' => [[272_000, 4.4, 16.5, 0.22, 5.5]], 'strictMode' => true],
        'us.openai.gpt-6.1-terra' => ['GPT-6.1 Terra (US)', 1_050_000, 128_000, true, true, 1.1, 5.5, 0.055, 1.375, 'tiers' => [[272_000, 2.2, 8.25, 0.11, 2.75]], 'strictMode' => true],
        'us.openai.gpt-6.2-astra' => ['GPT-6.2 Astra (US)', 1_050_000, 128_000, true, true, 8.8, 44.0, 0.44, 11.0, 'tiers' => [[272_000, 17.6, 66.0, 0.88, 22.0]], 'strictMode' => true],
        'us.openai.gpt-6.2-sol' => ['GPT-6.2 Sol (US)', 1_050_000, 128_000, true, true, 2.2, 11.0, 0.11, 2.75, 'tiers' => [[272_000, 4.4, 16.5, 0.22, 5.5]], 'strictMode' => true],
        'us.openai.gpt-6.3-astra' => ['GPT-6.3 Astra (US)', 1_050_000, 128_000, true, true, 8.8, 44.0, 0.44, 11.0, 'tiers' => [[272_000, 17.6, 66.0, 0.88, 22.0]], 'strictMode' => true],
        'us.writer.palmyra-x4-v1:0' => ['Palmyra X4 (US)', 122_880, 8_192, true, false, 2.5, 10.0, 0.0, 0.0],
        'us.writer.palmyra-x5-v1:0' => ['Palmyra X5 (US)', 1_040_000, 8_192, true, false, 0.6, 6.0, 0.0, 0.0],
        'us.xai.grok-4.6' => ['Grok 4.6 (US)', 500_000, 500_000, true, true, 2.2, 6.6, 0.55, 0.0],
        'us.xai.grok-4.7' => ['Grok 4.7 (US)', 524_288, 524_288, true, true, 2.2, 6.6, 0.55, 0.0, 'strictMode' => true],
        'us.zai.glm-5.3' => ['GLM-5.3 (US)', 1_000_000, 128_000, true, false, 1.848, 5.808, 0.3432, 2.31, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'strictMode' => true],
        'us.zai.glm-5.4' => ['GLM-5.4 (US)', 1_000_000, 131_072, true, true, 1.54, 4.84, 0.286, 1.925, 'strictMode' => true],
        'writer.palmyra-x4-v1:0' => ['Palmyra X4', 122_880, 8_192, true, false, 2.5, 10.0, 0.0, 0.0],
        'writer.palmyra-x5-v1:0' => ['Palmyra X5', 1_040_000, 8_192, true, false, 0.6, 6.0, 0.0, 0.0],
        'xai.grok-4.3' => ['Grok 4.3', 1_000_000, 131_072, true, true, 1.25, 2.5, 0.2, 0.0, 'strictMode' => true],
        'xai.grok-4.6' => ['Grok 4.6', 500_000, 500_000, true, true, 2.2, 6.6, 0.55, 0.0, 'strictMode' => true],
        'zai.glm-4.7' => ['GLM-4.7', 202_752, 131_072, true, false, 0.6, 2.2, 0.0, 0.0, 'strictMode' => true],
        'zai.glm-4.7-flash' => ['GLM-4.7-Flash', 202_752, 131_072, true, false, 0.07, 0.4, 0.0, 0.0, 'strictMode' => true],
        'zai.glm-5' => ['GLM-5', 202_752, 131_072, true, false, 1.0, 3.2, 0.0, 0.0, 'strictMode' => true],
        // <<< generated
    ];

    /**
     * id => [name, which API it speaks, context window, max tokens, reasoning, images]
     *
     * A column for the API, which none of the other tables needs: Copilot serves its Claude models
     * through Anthropic's Messages API, `gpt-5…` through the Responses one and the rest through the
     * completions shape, and which it is is a fact about the model rather than about the provider
     * — the generator's `copilotApi()`, upstream's rule.
     *
     * **Priced at models.dev's list prices**, as upstream's generator writes them
     * (`cost: getModelsDevCost(m.cost)`): Copilot is a subscription, and pig used to carry no price
     * here, so `/session` said $0.00 for a conversation pi reports at what its tokens are worth.
     * The windows are upstream's `GITHUB_COPILOT_EXTENDED_CONTEXT_MODELS` rule — 1,000,000 for the ids
     * GitHub lists, whatever models.dev says (200,000, 400,000 or 1,050,000) — and `gpt-6-sol`,
     * `gpt-6-luna` and `claude-opus-5.5` would be upstream's hand-added rows if models.dev dropped
     * them. The prices were written from upstream's published catalogue (`@earendil-works/pi-ai`
     * 1.1.0) as models.dev was not reachable; the other columns are the last regeneration's.
     *
     * @var array<string, array{0: string, 1: Api, 2: int, 3: int, 4: bool, 5: bool, 6: float, 7: float, 8: float, 9: float, thinkingLevelMap?: array<string, string|null>, tiers?: list<array{0: int, 1: float, 2: float, 3: float, 4: float}>, effortLevelMap?: array<string, string|null>, noThinkingToggle?: true}>
     */
    private const array COPILOT_MODELS = [
        // >>> generated from models.dev — rewritten by scripts/generate-models.php
        'claude-fable-5.1' => ['Claude Fable 5.1', Api::AnthropicMessages, 1_000_000, 128_000, true, true, 10.0, 50.0, 0.25, 12.5, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'noThinkingToggle' => true],
        'claude-fable-5.2' => ['Claude Fable 5.2', Api::AnthropicMessages, 1_000_000, 128_000, true, true, 8.0, 40.0, 0.2, 10.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'noThinkingToggle' => true],
        'claude-haiku-4.5' => ['Claude Haiku 4.5 (latest)', Api::AnthropicMessages, 200_000, 64_000, true, true, 1.0, 5.0, 0.1, 1.25],
        'claude-haiku-5.5' => ['Claude Haiku 5.5', Api::AnthropicMessages, 1_000_000, 128_000, true, true, 0.1, 0.5, 0.01, 0.125, 'tiers' => [[100_000, 0.5, 2.5, 0.05, 0.625]], 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'claude-opus-4.8' => ['Claude Opus 4.8', Api::AnthropicMessages, 1_000_000, 64_000, true, true, 5.0, 25.0, 0.5, 6.25, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'claude-opus-5.5' => ['Claude Opus 5.5', Api::AnthropicMessages, 1_000_000, 128_000, true, true, 4.0, 20.0, 0.2, 5.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'noThinkingToggle' => true],
        'claude-opus-5.6' => ['Claude Opus 5.6', Api::AnthropicMessages, 1_000_000, 128_000, true, true, 4.0, 20.0, 0.2, 5.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'noThinkingToggle' => true],
        'claude-sonnet-4.6' => ['Claude Sonnet 4.6', Api::AnthropicMessages, 1_000_000, 32_000, true, true, 3.0, 15.0, 0.3, 3.75, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'claude-sonnet-5' => ['Claude Sonnet 5', Api::AnthropicMessages, 1_000_000, 128_000, true, true, 2.0, 10.0, 0.2, 2.5, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'claude-sonnet-5.5' => ['Claude Sonnet 5.5', Api::AnthropicMessages, 1_000_000, 128_000, true, true, 2.0, 10.0, 0.1, 2.5, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'noThinkingToggle' => true],
        'claude-sonnet-5.6' => ['Claude Sonnet 5.6', Api::AnthropicMessages, 1_000_000, 128_000, true, true, 2.0, 10.0, 0.1, 2.5, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'noThinkingToggle' => true],
        'gemini-4-carbon' => ['Gemini 4 Carbon', Api::OpenAiCompletions, 1_048_576, 65_536, true, true, 4.0, 20.0, 0.2, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'gemini-4-hydrogen' => ['Gemini 4 Hydrogen', Api::OpenAiCompletions, 1_048_576, 65_536, true, true, 1.5, 7.5, 0.075, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'gemini-4-neon' => ['Gemini 4 Neon', Api::OpenAiCompletions, 1_048_576, 65_536, true, true, 3.0, 15.0, 0.15, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'gemini-helium' => ['Gemini Helium', Api::OpenAiCompletions, 1_048_576, 65_536, true, true, 1.5, 7.5, 0.075, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'gpt-5.3-codex' => ['GPT-5.3 Codex', Api::OpenAiResponses, 1_000_000, 128_000, true, true, 1.75, 14.0, 0.175, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'gpt-5.4-nano' => ['GPT-5.4 nano', Api::OpenAiResponses, 400_000, 128_000, true, true, 0.2, 1.25, 0.02, 0.0, 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'gpt-5.6-luna' => ['GPT-5.6 Luna', Api::OpenAiResponses, 1_050_000, 128_000, true, true, 0.2, 1.2, 0.02, 0.25, 'tiers' => [[200_000, 0.4, 1.8, 0.04, 0.5]], 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'gpt-5.6-sol' => ['GPT-5.6 Sol', Api::OpenAiResponses, 1_050_000, 128_000, true, true, 4.0, 20.0, 0.4, 5.0, 'tiers' => [[272_000, 8.0, 30.0, 0.8, 10.0]], 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'gpt-6-astra' => ['GPT-6 Astra', Api::OpenAiResponses, 1_000_000, 128_000, true, true, 10.0, 50.0, 1.0, 12.5, 'tiers' => [[272_000, 20.0, 75.0, 2.0, 25.0]], 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'gpt-6-luna' => ['GPT-6 Luna', Api::OpenAiResponses, 1_000_000, 128_000, true, true, 0.1, 0.5, 0.01, 0.125, 'tiers' => [[272_000, 0.2, 0.75, 0.02, 0.25]], 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'gpt-6-sol' => ['GPT-6 Sol', Api::OpenAiResponses, 1_000_000, 128_000, true, true, 2.0, 10.0, 0.2, 2.5, 'tiers' => [[272_000, 4.0, 15.0, 0.4, 5.0]], 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'gpt-6.1-sol' => ['GPT-6.1 Sol', Api::OpenAiResponses, 1_050_000, 128_000, true, true, 2.0, 10.0, 0.1, 2.5, 'tiers' => [[272_000, 4.0, 15.0, 0.2, 5.0]], 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'gpt-6.1-terra' => ['GPT-6.1 Terra', Api::OpenAiResponses, 1_050_000, 128_000, true, true, 1.0, 5.0, 0.05, 1.25, 'tiers' => [[272_000, 2.0, 7.5, 0.1, 2.5]], 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'gpt-6.2-astra' => ['GPT-6.2 Astra', Api::OpenAiResponses, 1_050_000, 128_000, true, true, 8.0, 40.0, 0.4, 10.0, 'tiers' => [[272_000, 16.0, 60.0, 0.8, 20.0]], 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'gpt-6.2-sol' => ['GPT-6.2 Sol', Api::OpenAiResponses, 1_050_000, 128_000, true, true, 2.0, 10.0, 0.1, 2.5, 'tiers' => [[272_000, 4.0, 15.0, 0.2, 5.0]], 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'gpt-6.3-astra' => ['GPT-6.3 Astra', Api::OpenAiResponses, 1_050_000, 128_000, true, true, 8.0, 40.0, 0.4, 10.0, 'tiers' => [[272_000, 16.0, 60.0, 0.8, 20.0]], 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'grok-4.7' => ['Grok 4.7', Api::OpenAiResponses, 500_000, 128_000, true, true, 2.0, 6.0, 0.5, 0.0, 'tiers' => [[200_000, 4.0, 12.0, 1.0, 0.0]], 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'kimi-k3.1-pro' => ['Kimi K3.1 Pro', Api::OpenAiCompletions, 1_048_576, 1_048_576, true, true, 2.0, 10.0, 0.2, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'mai-code-2' => ['MAI Code 2', Api::OpenAiResponses, 1_050_000, 128_000, true, true, 1.0, 5.0, 0.05, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'mai-code-2-flash' => ['MAI Code 2 Flash', Api::OpenAiResponses, 1_050_000, 128_000, true, true, 0.1, 0.5, 0.01, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        // <<< generated
    ];

    /**
     * Azure OpenAI's (`Providers\AzureOpenAiResponses`, and `Providers\Azure` for the one Chat
     * Completions row), as upstream's generator writes the `azure` provider: **a clone of every
     * `openai` Responses row** on `azure-openai-responses` — taken before the compat and thinking
     * metadata are applied, so no `supportsStrictMode`, no tool search and no models.dev efforts, and
     * with the `openai` row's cost, long-context tier included (upstream #11949: Azure bills it too) —
     * at `AZURE_CONTEXT_WINDOW_OVERRIDES`' window where it
     * names one ("Azure Foundry deploys these with larger context windows than OpenAI's own short-tier
     * defaults"); and DeepSeek V4 Pro on Chat Completions at Azure's own rates ("Azure resells DeepSeek
     * at its own rates. US data zone, checked 2026-09-16"). An api per row, as Copilot's table has.
     *
     * "Azure models ship without a baseUrl: one resource per user, resolved per request" — every row's
     * is `''`, and `AzureOpenAiConfig` works the endpoint out per request.
     *
     * The rows were written from upstream's published catalogue (`@earendil-works/pi-ai` 1.1.0), as
     * models.dev was not reachable to regenerate.
     *
     * @var array<string, array{0: string, 1: Api, 2: int, 3: int, 4: bool, 5: bool, 6: float, 7: float, 8: float, 9: float}>
     */
    private const array AZURE_MODELS = [
        // >>> generated from models.dev — rewritten by scripts/generate-models.php
        'deepseek-v4-pro' => ['DeepSeek V4 Pro', Api::OpenAiCompletions, 1_000_000, 384_000, true, false, 1.925, 3.828, 0.165, 0.0],
        'gpt-4.1' => ['GPT-4.1', Api::AzureOpenAiResponses, 1_047_576, 32_768, false, true, 2.0, 8.0, 0.5, 0.0],
        'gpt-4.1-mini' => ['GPT-4.1 mini', Api::AzureOpenAiResponses, 1_047_576, 32_768, false, true, 0.4, 1.6, 0.1, 0.0],
        'gpt-4o' => ['GPT-4o', Api::AzureOpenAiResponses, 128_000, 16_384, false, true, 2.5, 10.0, 1.25, 0.0],
        'gpt-4o-2024-08-06' => ['GPT-4o (2024-08-06)', Api::AzureOpenAiResponses, 128_000, 16_384, false, true, 2.5, 10.0, 1.25, 0.0],
        'gpt-4o-2024-11-20' => ['GPT-4o (2024-11-20)', Api::AzureOpenAiResponses, 128_000, 16_384, false, true, 2.5, 10.0, 1.25, 0.0],
        'gpt-4o-mini' => ['GPT-4o mini', Api::AzureOpenAiResponses, 128_000, 16_384, false, true, 0.15, 0.6, 0.075, 0.0],
        'gpt-5.1' => ['GPT-5.1', Api::AzureOpenAiResponses, 400_000, 128_000, true, true, 1.25, 10.0, 0.125, 0.0],
        'gpt-5.2' => ['GPT-5.2', Api::AzureOpenAiResponses, 400_000, 128_000, true, true, 1.75, 14.0, 0.175, 0.0],
        'gpt-5.2-pro' => ['GPT-5.2 Pro', Api::AzureOpenAiResponses, 400_000, 128_000, true, true, 21.0, 168.0, 0.0, 0.0],
        'gpt-5.3-codex' => ['GPT-5.3 Codex', Api::AzureOpenAiResponses, 400_000, 128_000, true, true, 1.75, 14.0, 0.175, 0.0],
        'gpt-5.4' => ['GPT-5.4', Api::AzureOpenAiResponses, 1_050_000, 128_000, true, true, 2.5, 15.0, 0.25, 0.0, 'tiers' => [[272_000, 5.0, 22.5, 0.5, 0.0]]],
        'gpt-5.4-mini' => ['GPT-5.4 mini', Api::AzureOpenAiResponses, 400_000, 128_000, true, true, 0.75, 4.5, 0.075, 0.0],
        'gpt-5.4-nano' => ['GPT-5.4 nano', Api::AzureOpenAiResponses, 400_000, 128_000, true, true, 0.2, 1.25, 0.02, 0.0],
        'gpt-5.4-pro' => ['GPT-5.4 Pro', Api::AzureOpenAiResponses, 1_050_000, 128_000, true, true, 30.0, 180.0, 0.0, 0.0, 'tiers' => [[272_000, 60.0, 270.0, 0.0, 0.0]]],
        'gpt-5.5' => ['GPT-5.5', Api::AzureOpenAiResponses, 1_050_000, 128_000, true, true, 5.0, 30.0, 0.5, 0.0, 'tiers' => [[272_000, 10.0, 45.0, 1.0, 0.0]]],
        'gpt-5.5-pro' => ['GPT-5.5 Pro', Api::AzureOpenAiResponses, 1_050_000, 128_000, true, true, 30.0, 180.0, 0.0, 0.0, 'tiers' => [[272_000, 60.0, 270.0, 0.0, 0.0]]],
        'gpt-5.6-luna' => ['GPT-5.6 Luna', Api::AzureOpenAiResponses, 1_050_000, 128_000, true, true, 0.2, 1.2, 0.02, 0.25, 'tiers' => [[272_000, 0.4, 1.8, 0.04, 0.5]]],
        'gpt-5.6-sol' => ['GPT-5.6 Sol', Api::AzureOpenAiResponses, 1_050_000, 128_000, true, true, 4.0, 20.0, 0.4, 5.0, 'tiers' => [[272_000, 8.0, 30.0, 0.8, 10.0]]],
        'gpt-5.6-terra' => ['GPT-5.6 Terra', Api::AzureOpenAiResponses, 1_050_000, 128_000, true, true, 2.0, 12.0, 0.2, 2.5, 'tiers' => [[272_000, 4.0, 18.0, 0.4, 5.0]]],
        'gpt-6-astra' => ['GPT-6 Astra', Api::AzureOpenAiResponses, 1_050_000, 128_000, true, true, 10.0, 50.0, 1.0, 12.5, 'tiers' => [[272_000, 20.0, 75.0, 2.0, 25.0]]],
        'gpt-6-astra-healthcare' => ['GPT-6 Astra Healthcare', Api::AzureOpenAiResponses, 1_050_000, 128_000, true, true, 10.0, 50.0, 1.0, 0.0, 'tiers' => [[272_000, 20.0, 75.0, 2.0, 0.0]]],
        'gpt-6-luna' => ['GPT-6 Luna', Api::AzureOpenAiResponses, 1_050_000, 128_000, true, true, 0.1, 0.5, 0.01, 0.125, 'tiers' => [[272_000, 0.2, 0.75, 0.02, 0.25]]],
        'gpt-6-luna-healthcare' => ['GPT-6 Luna Healthcare', Api::AzureOpenAiResponses, 1_050_000, 128_000, true, true, 0.1, 0.5, 0.01, 0.125, 'tiers' => [[272_000, 0.2, 0.75, 0.02, 0.25]]],
        'gpt-6-sol' => ['GPT-6 Sol', Api::AzureOpenAiResponses, 1_050_000, 128_000, true, true, 2.0, 10.0, 0.2, 2.5, 'tiers' => [[272_000, 4.0, 15.0, 0.4, 5.0]]],
        'gpt-6.1-sol' => ['GPT-6.1 Sol', Api::AzureOpenAiResponses, 1_050_000, 128_000, true, true, 2.0, 10.0, 0.1, 2.5, 'tiers' => [[272_000, 4.0, 15.0, 0.2, 5.0]]],
        'gpt-6.1-sol-healthcare' => ['GPT-6.1 Sol Healthcare', Api::AzureOpenAiResponses, 1_050_000, 128_000, true, true, 2.0, 10.0, 0.1, 0.0, 'tiers' => [[272_000, 4.0, 15.0, 0.2, 0.0]]],
        'gpt-6.1-terra' => ['GPT-6.1 Terra', Api::AzureOpenAiResponses, 1_050_000, 128_000, true, true, 1.0, 5.0, 0.05, 1.25, 'tiers' => [[272_000, 2.0, 7.5, 0.1, 2.5]]],
        'gpt-6.1-terra-healthcare' => ['GPT-6.1 Terra Healthcare', Api::AzureOpenAiResponses, 1_050_000, 128_000, true, true, 1.0, 5.0, 0.05, 1.25, 'tiers' => [[272_000, 2.0, 7.5, 0.1, 2.5]]],
        'gpt-6.2-astra' => ['GPT-6.2 Astra', Api::AzureOpenAiResponses, 1_050_000, 128_000, true, true, 8.0, 40.0, 0.4, 10.0, 'tiers' => [[272_000, 16.0, 60.0, 0.8, 20.0]]],
        'gpt-6.2-astra-healthcare' => ['GPT-6.2 Astra Healthcare', Api::AzureOpenAiResponses, 1_050_000, 128_000, true, true, 8.0, 40.0, 0.4, 10.0, 'tiers' => [[272_000, 16.0, 60.0, 0.8, 20.0]]],
        'gpt-6.2-sol' => ['GPT-6.2 Sol', Api::AzureOpenAiResponses, 1_050_000, 128_000, true, true, 2.0, 10.0, 0.1, 2.5, 'tiers' => [[272_000, 4.0, 15.0, 0.2, 5.0]]],
        'gpt-6.2-sol-healthcare' => ['GPT-6.2 Sol Healthcare', Api::AzureOpenAiResponses, 1_050_000, 128_000, true, true, 2.0, 10.0, 0.1, 2.5, 'tiers' => [[272_000, 4.0, 15.0, 0.2, 5.0]]],
        'gpt-6.3-astra' => ['GPT-6.3 Astra', Api::AzureOpenAiResponses, 272_000, 128_000, true, true, 8.0, 40.0, 0.4, 10.0, 'tiers' => [[272_000, 16.0, 60.0, 0.8, 20.0]]],
        'gpt-6.3-astra-healthcare' => ['GPT-6.3 Astra Healthcare', Api::AzureOpenAiResponses, 1_050_000, 128_000, true, true, 8.0, 40.0, 0.4, 10.0, 'tiers' => [[272_000, 16.0, 60.0, 0.8, 20.0]]],
        'gpt-daybreak-blue-latest' => ['Daybreak Blue', Api::AzureOpenAiResponses, 1_050_000, 128_000, true, true, 5.0, 30.0, 0.5, 6.25, 'tiers' => [[272_000, 10.0, 45.0, 1.0, 12.5]]],
        'gpt-daybreak-red-latest' => ['Daybreak Red', Api::AzureOpenAiResponses, 400_000, 128_000, true, true, 12.5, 75.0, 1.25, 15.625],
        // <<< generated
    ];

    /**
     * ChatGPT's Codex backend (`Providers\OpenAiCodexResponses`), signed in with a ChatGPT Plus/Pro
     * subscription. Not from models.dev: upstream's generator keeps "a small, explicit list to avoid
     * aliases" (`codexModels`), only those the backend accepts for ChatGPT accounts (#11173), at Codex's
     * 272k window — GPT-6.1 Sol's and Terra's is 500k, the default `/backend-api/codex/models` returns — and 128k
     * output, priced at
     * `withOpenAiLongContextPricing(OPENAI_STANDARD_COSTS[id])` — the generator's `CODEX_MODELS`.
     *
     * @var array<string, array{0: string, 1: int, 2: int, 3: bool, 4: bool, 5: float, 6: float, 7: float, 8: float, tiers?: list<array{0: int, 1: float, 2: float, 3: float, 4: float}>}>
     */
    private const array OPENAI_CODEX_MODELS = [
        // >>> generated from models.dev — rewritten by scripts/generate-models.php
        'gpt-5.6-luna' => ['GPT-5.6 Luna', 272_000, 128_000, true, true, 0.2, 1.2, 0.02, 0.25, 'tiers' => [[272_000, 0.4, 1.8, 0.04, 0.5]]],
        'gpt-5.6-sol' => ['GPT-5.6 Sol', 272_000, 128_000, true, true, 4.0, 20.0, 0.4, 5.0, 'tiers' => [[272_000, 8.0, 30.0, 0.8, 10.0]]],
        'gpt-5.6-terra' => ['GPT-5.6 Terra', 272_000, 128_000, true, true, 2.0, 12.0, 0.2, 2.5, 'tiers' => [[272_000, 4.0, 18.0, 0.4, 5.0]]],
        'gpt-6-astra' => ['GPT-6 Astra', 272_000, 128_000, true, true, 10.0, 50.0, 1.0, 12.5, 'tiers' => [[272_000, 20.0, 75.0, 2.0, 25.0]]],
        'gpt-6-luna' => ['GPT-6 Luna', 272_000, 128_000, true, true, 0.1, 0.5, 0.01, 0.125, 'tiers' => [[272_000, 0.2, 0.75, 0.02, 0.25]]],
        'gpt-6-sol' => ['GPT-6 Sol', 272_000, 128_000, true, true, 2.0, 10.0, 0.2, 2.5, 'tiers' => [[272_000, 4.0, 15.0, 0.4, 5.0]]],
        'gpt-6.1-sol' => ['GPT-6.1 Sol', 500_000, 128_000, true, true, 2.0, 10.0, 0.1, 2.5, 'tiers' => [[272_000, 4.0, 15.0, 0.2, 5.0]]],
        'gpt-6.1-terra' => ['GPT-6.1 Terra', 500_000, 128_000, true, true, 1.0, 5.0, 0.05, 1.25, 'tiers' => [[272_000, 2.0, 7.5, 0.1, 2.5]]],
        'gpt-6.2-astra' => ['GPT-6.2 Astra', 272_000, 128_000, true, true, 8.0, 40.0, 0.4, 10.0, 'tiers' => [[272_000, 16.0, 60.0, 0.8, 20.0]]],
        'gpt-6.2-sol' => ['GPT-6.2 Sol', 500_000, 128_000, true, true, 2.0, 10.0, 0.1, 2.5, 'tiers' => [[272_000, 4.0, 15.0, 0.2, 5.0]]],
        'gpt-6.3-astra' => ['GPT-6.3 Astra', 272_000, 128_000, true, true, 8.0, 40.0, 0.4, 10.0, 'tiers' => [[272_000, 16.0, 60.0, 0.8, 20.0]]],
        // <<< generated
    ];

    /**
     * Every built-in classifier model, keyed `provider/id` — upstream's `CLASSIFIER_MODELS`: models.dev's
     * decision model `typesafe/jev-latest` as `typesafe/jev-latest` (`loadModelsDevClassifierModels()`,
     * "The canonical models.dev entry has no direct-provider pricing … so classify() results carry
     * token counts but price them at zero"), OpenRouter's `?output_modalities=decisions` listing and
     * Vercel AI Gateway's `decision` models (both on TypeSafe's System One), OpenCode Zen's hand-kept
     * Jev rows ("Neither its /zen/v1/models listing nor models.dev carries metadata for it") and
     * Workers AI's ("Workers AI has no unauthenticated catalog and models.dev does not list its
     * System One models yet").
     *
     * Each row is `[name, api, baseUrl, contextWindow, input, $in, $out, $cacheRead, $cacheWrite]`, plus
     * `tiers` under its own key where the price has one. No `inputLimits`: the generator's
     * `applyImageInputMetadata()` never sees a classifier.
     *
     * `openai/gpt-6-luna` is upstream's hand-kept `OPENAI_CLASSIFIER_MODELS` row (ce8972a0e): the
     * Decisions API's only model, billing input tokens only with the chat requests' long-context
     * multiplier. A System One row's `compat` says how its service takes images (`SystemOneCompat`,
     * upstream 7f225f25d).
     *
     * @var array<string, array{0: string, 1: ClassifierApi, 2: string, 3: int, 4: list<string>, 5: float, 6: float, 7: float, 8: float, tiers?: list<array{0: int, 1: float, 2: float, 3: float, 4: float}>, compat?: array<string, string|bool>}>
     */
    private const array CLASSIFIER_MODELS = [
        // >>> generated from models.dev — rewritten by scripts/generate-models.php
        'cloudflare-workers-ai/@cf/cloudflare/clef' => ['Clef', ClassifierApi::CloudflareWorkersAiSystemOne, 'https://api.cloudflare.com/client/v4/accounts/{CLOUDFLARE_ACCOUNT_ID}/ai', 65_536, ['text', 'image'], 0.24, 0.0, 0.0, 0.0, 'compat' => ['imageInput' => 'images']],
        'cloudflare-workers-ai/@cf/cloudflare/clef-flash' => ['Clef Flash', ClassifierApi::CloudflareWorkersAiSystemOne, 'https://api.cloudflare.com/client/v4/accounts/{CLOUDFLARE_ACCOUNT_ID}/ai', 24_576, ['text', 'image'], 0.038, 0.0, 0.0, 0.0, 'compat' => ['imageInput' => 'images']],
        'cloudflare-workers-ai/@cf/cloudflare/clef-omni' => ['Clef Omni', ClassifierApi::CloudflareWorkersAiSystemOne, 'https://api.cloudflare.com/client/v4/accounts/{CLOUDFLARE_ACCOUNT_ID}/ai', 64_000, ['text', 'image'], 0.15, 0.0, 0.0, 0.0, 'compat' => ['imageInput' => 'images']],
        'cloudflare-workers-ai/typesafe/jev' => ['Jev', ClassifierApi::CloudflareWorkersAiSystemOne, 'https://api.cloudflare.com/client/v4/accounts/{CLOUDFLARE_ACCOUNT_ID}/ai', 32_000, ['text', 'image'], 0.042, 0.0, 0.0, 0.0, 'compat' => ['imageInput' => 'assets']],
        'cloudflare-workers-ai/typesafe/jev-1.14.0' => ['Jev 1.14', ClassifierApi::CloudflareWorkersAiSystemOne, 'https://api.cloudflare.com/client/v4/accounts/{CLOUDFLARE_ACCOUNT_ID}/ai', 32_000, ['text', 'image'], 0.042, 0.0, 0.0, 0.0, 'compat' => ['imageInput' => 'assets']],
        'github-copilot/gpt-6-luna-decisions' => ['GPT-6 Luna Decisions', ClassifierApi::OpenAiDecisions, 'https://api.individual.githubcopilot.com', 872_000, ['text', 'image'], 0.1, 0.0, 0.1, 0.1, 'tiers' => [[272_000, 0.2, 0.0, 0.2, 0.2]]],
        'github-copilot/microsoft-decision-1' => ['Microsoft-Decision-1', ClassifierApi::TypesafeSystemOne, 'https://api.individual.githubcopilot.com', 32_768, ['text'], 0.042, 0.0, 0.0, 0.0],
        'openai/gpt-6-luna' => ['GPT-6 Luna', ClassifierApi::OpenAiDecisions, 'https://api.openai.com/v1', 922_000, ['text', 'image'], 0.1, 0.0, 0.1, 0.1, 'tiers' => [[272_000, 0.2, 0.0, 0.2, 0.2]]],
        'opencode/jev-1.13' => ['Jev 1.13', ClassifierApi::TypesafeSystemOne, 'https://opencode.ai/inference/systemone/v1', 32_000, ['text'], 0.042, 0.0, 0.0, 0.0],
        'opencode/jev-1.13-free' => ['Jev 1.13 Free', ClassifierApi::TypesafeSystemOne, 'https://opencode.ai/inference/systemone/v1', 32_000, ['text'], 0.0, 0.0, 0.0, 0.0],
        'openrouter/antdigital/lingdt-decision-fast-1.0:free' => ['Ant Digital: LingDT Decision Fast 1.0 (free)', ClassifierApi::TypesafeSystemOne, 'https://openrouter.ai/api/v1', 32_768, ['text'], 0.0, 0.0, 0.0, 0.0, 'compat' => ['imageInput' => 'state-image-urls', 'sendImageOptInHeader' => false]],
        'openrouter/baseten/bison-1' => ['Baseten: Bison 1', ClassifierApi::TypesafeSystemOne, 'https://openrouter.ai/api/v1', 135_168, ['text', 'image'], 0.1, 0.0, 0.0, 0.0, 'compat' => ['imageInput' => 'state-image-urls', 'sendImageOptInHeader' => false]],
        'openrouter/baseten/elephant-1' => ['Baseten: Elephant 1', ClassifierApi::TypesafeSystemOne, 'https://openrouter.ai/api/v1', 16_384, ['text', 'image'], 0.035, 0.0, 0.0, 0.0, 'compat' => ['imageInput' => 'state-image-urls', 'sendImageOptInHeader' => false]],
        'openrouter/baseten/groundhog-1' => ['Baseten: Groundhog 1', ClassifierApi::TypesafeSystemOne, 'https://openrouter.ai/api/v1', 131_072, ['text', 'image'], 0.035, 0.0, 0.0, 0.0, 'compat' => ['imageInput' => 'state-image-urls', 'sendImageOptInHeader' => false]],
        'openrouter/baseten/joey-1' => ['Baseten: Joey 1', ClassifierApi::TypesafeSystemOne, 'https://openrouter.ai/api/v1', 16_384, ['text', 'image'], 0.01, 0.0, 0.0, 0.0, 'compat' => ['imageInput' => 'state-image-urls', 'sendImageOptInHeader' => false]],
        'openrouter/baseten/mammoth-1' => ['Baseten: Mammoth 1', ClassifierApi::TypesafeSystemOne, 'https://openrouter.ai/api/v1', 16_384, ['text', 'image'], 0.1, 0.0, 0.0, 0.0, 'compat' => ['imageInput' => 'state-image-urls', 'sendImageOptInHeader' => false]],
        'openrouter/celeris/celeris-1.1-decision' => ['Celeris: Celeris 1.1 Decision', ClassifierApi::TypesafeSystemOne, 'https://openrouter.ai/api/v1', 131_072, ['text'], 0.004, 0.0, 0.0, 0.0, 'compat' => ['imageInput' => 'state-image-urls', 'sendImageOptInHeader' => false]],
        'openrouter/cloudflare/clairic' => ['Cloudflare: Clairic', ClassifierApi::TypesafeSystemOne, 'https://openrouter.ai/api/v1', 65_536, ['text', 'image'], 0.1, 0.0, 0.0, 0.0, 'compat' => ['imageInput' => 'state-image-urls', 'sendImageOptInHeader' => false]],
        'openrouter/cloudflare/clef' => ['Cloudflare: Clef', ClassifierApi::TypesafeSystemOne, 'https://openrouter.ai/api/v1', 65_537, ['text', 'image'], 0.192, 0.0, 0.0, 0.0, 'compat' => ['imageInput' => 'state-image-urls', 'sendImageOptInHeader' => false]],
        'openrouter/cloudflare/clef-2' => ['Cloudflare: Clef 2', ClassifierApi::TypesafeSystemOne, 'https://openrouter.ai/api/v1', 65_536, ['text', 'image'], 0.24, 0.0, 0.0, 0.0, 'compat' => ['imageInput' => 'state-image-urls', 'sendImageOptInHeader' => false]],
        'openrouter/cloudflare/clef-flash' => ['Cloudflare: Clef Flash', ClassifierApi::TypesafeSystemOne, 'https://openrouter.ai/api/v1', 24_576, ['text', 'image'], 0.038, 0.0, 0.0, 0.0, 'compat' => ['imageInput' => 'state-image-urls', 'sendImageOptInHeader' => false]],
        'openrouter/cloudflare/clef-omni' => ['Cloudflare: Clef Omni', ClassifierApi::TypesafeSystemOne, 'https://openrouter.ai/api/v1', 65_536, ['text', 'image'], 0.15, 0.0, 0.0, 0.0, 'compat' => ['imageInput' => 'state-image-urls', 'sendImageOptInHeader' => false]],
        'openrouter/google/gemini-decision-1' => ['Google: Gemini Decision 1', ClassifierApi::TypesafeSystemOne, 'https://openrouter.ai/api/v1', 262_144, ['text', 'image'], 0.1, 0.0, 0.0, 0.0, 'compat' => ['imageInput' => 'state-image-urls', 'sendImageOptInHeader' => false]],
        'openrouter/google/gemini-decision-2' => ['Google: Gemini Decision 2', ClassifierApi::TypesafeSystemOne, 'https://openrouter.ai/api/v1', 262_144, ['text', 'image'], 0.1, 0.0, 0.0, 0.0, 'compat' => ['imageInput' => 'state-image-urls', 'sendImageOptInHeader' => false]],
        'openrouter/heygen/heygen-decision-1' => ['HeyGen: HeyGen Decision 1', ClassifierApi::TypesafeSystemOne, 'https://openrouter.ai/api/v1', 262_144, ['text', 'image'], 0.14, 0.0, 0.0, 0.0, 'compat' => ['imageInput' => 'state-image-urls', 'sendImageOptInHeader' => false]],
        'openrouter/heygen/heygen-decision-1-turbo' => ['HeyGen: HeyGen Decision 1 Turbo', ClassifierApi::TypesafeSystemOne, 'https://openrouter.ai/api/v1', 262_144, ['text', 'image'], 0.09, 0.0, 0.0, 0.0, 'compat' => ['imageInput' => 'state-image-urls', 'sendImageOptInHeader' => false]],
        'openrouter/jaredpalmer/kev-4b' => ['Jared Palmer: Kev 4B', ClassifierApi::TypesafeSystemOne, 'https://openrouter.ai/api/v1', 8_192, ['text'], 0.042, 0.0, 0.0, 0.0, 'compat' => ['imageInput' => 'state-image-urls', 'sendImageOptInHeader' => false]],
        'openrouter/langchain/raven-1' => ['LangChain: raven-1', ClassifierApi::TypesafeSystemOne, 'https://openrouter.ai/api/v1', 5_000_000, ['text'], 0.001875, 0.0, 0.0, 0.0, 'compat' => ['imageInput' => 'state-image-urls', 'sendImageOptInHeader' => false]],
        'openrouter/levanto/sage2' => ['Levanto: Sage2', ClassifierApi::TypesafeSystemOne, 'https://openrouter.ai/api/v1', 32_768, ['text'], 0.1, 1.0, 0.0, 0.0, 'compat' => ['imageInput' => 'state-image-urls', 'sendImageOptInHeader' => false]],
        'openrouter/liquid/d1-ultra' => ['LiquidAI: d1-ultra', ClassifierApi::TypesafeSystemOne, 'https://openrouter.ai/api/v1', 32_768, ['text', 'image'], 0.042, 0.0, 0.042, 0.0, 'compat' => ['imageInput' => 'state-image-urls', 'sendImageOptInHeader' => false]],
        'openrouter/liquid/d1.2' => ['LiquidAI: d1.2', ClassifierApi::TypesafeSystemOne, 'https://openrouter.ai/api/v1', 65_536, ['text', 'image'], 0.02, 0.0, 0.0, 0.0, 'compat' => ['imageInput' => 'state-image-urls', 'sendImageOptInHeader' => false]],
        'openrouter/liquid/d1.3' => ['LiquidAI: d1.3', ClassifierApi::TypesafeSystemOne, 'https://openrouter.ai/api/v1', 65_536, ['text', 'image'], 0.02, 0.0, 0.0, 0.0, 'compat' => ['imageInput' => 'state-image-urls', 'sendImageOptInHeader' => false]],
        'openrouter/liquid/d1.3-ultra' => ['LiquidAI: d1.3-ultra', ClassifierApi::TypesafeSystemOne, 'https://openrouter.ai/api/v1', 65_536, ['text', 'image'], 0.042, 0.0, 0.0, 0.0, 'compat' => ['imageInput' => 'state-image-urls', 'sendImageOptInHeader' => false]],
        'openrouter/microsoft/microsoft-decision-1' => ['Microsoft: Microsoft-Decision-1', ClassifierApi::TypesafeSystemOne, 'https://openrouter.ai/api/v1', 32_768, ['text'], 0.042, 0.0, 0.0, 0.0, 'compat' => ['imageInput' => 'state-image-urls', 'sendImageOptInHeader' => false]],
        'openrouter/microsoft/microsoft-decision-1.1' => ['Microsoft: Microsoft-Decision-1.1', ClassifierApi::TypesafeSystemOne, 'https://openrouter.ai/api/v1', 32_768, ['text', 'image'], 0.042, 0.0, 0.0, 0.0, 'compat' => ['imageInput' => 'state-image-urls', 'sendImageOptInHeader' => false]],
        'openrouter/morph/prism' => ['Morph: Prism', ClassifierApi::TypesafeSystemOne, 'https://openrouter.ai/api/v1', 16_384, ['text'], 0.042, 0.0, 0.0, 0.0, 'compat' => ['imageInput' => 'state-image-urls', 'sendImageOptInHeader' => false]],
        'openrouter/morph/reflex' => ['Morph: Reflex', ClassifierApi::TypesafeSystemOne, 'https://openrouter.ai/api/v1', 65_536, ['text', 'image'], 0.042, 0.0, 0.002, 0.0, 'compat' => ['imageInput' => 'state-image-urls', 'sendImageOptInHeader' => false]],
        'openrouter/nace-ai/drex-max-v2' => ['Nace.AI: Drex Max v2', ClassifierApi::TypesafeSystemOne, 'https://openrouter.ai/api/v1', 262_144, ['text', 'image'], 0.06, 0.0, 0.06, 0.0, 'compat' => ['imageInput' => 'state-image-urls', 'sendImageOptInHeader' => false]],
        'openrouter/nvidia/nemotron-3.5-decision-8b' => ['NVIDIA: Nemotron 3.5 Decision 8B', ClassifierApi::TypesafeSystemOne, 'https://openrouter.ai/api/v1', 131_072, ['text'], 0.042, 0.0, 0.0, 0.0, 'compat' => ['imageInput' => 'state-image-urls', 'sendImageOptInHeader' => false]],
        'openrouter/openai/gpt-6-luna-decisions' => ['OpenAI: GPT-6 Luna Decisions', ClassifierApi::TypesafeSystemOne, 'https://openrouter.ai/api/v1', 1_050_000, ['text', 'image'], 0.1, 0.0, 0.0, 0.0, 'compat' => ['imageInput' => 'state-image-urls', 'sendImageOptInHeader' => false]],
        'openrouter/parallel/decisions-fast' => ['Parallel: Decisions Fast', ClassifierApi::TypesafeSystemOne, 'https://openrouter.ai/api/v1', 32_000, ['text'], 0.0, 0.0, 0.0, 0.0, 'compat' => ['imageInput' => 'state-image-urls', 'sendImageOptInHeader' => false]],
        'openrouter/perplexity/guardian-1-decider' => ['Perplexity: Guardian 1 Decider', ClassifierApi::TypesafeSystemOne, 'https://openrouter.ai/api/v1', 262_144, ['text', 'image'], 0.02, 0.0, 0.0, 0.0, 'compat' => ['imageInput' => 'state-image-urls', 'sendImageOptInHeader' => false]],
        'openrouter/perplexity/pplx-decider-flash-v1.3:free' => ['Perplexity: Decider Flash V1.3 (free)', ClassifierApi::TypesafeSystemOne, 'https://openrouter.ai/api/v1', 262_144, ['text', 'image'], 0.0, 0.0, 0.0, 0.0, 'compat' => ['imageInput' => 'state-image-urls', 'sendImageOptInHeader' => false]],
        'openrouter/perplexity/pplx-decider-v1.2' => ['Perplexity: Decider V1.2', ClassifierApi::TypesafeSystemOne, 'https://openrouter.ai/api/v1', 262_144, ['text', 'image'], 0.02, 0.0, 0.0, 0.0, 'compat' => ['imageInput' => 'state-image-urls', 'sendImageOptInHeader' => false]],
        'openrouter/perplexity/pplx-decider-v1.3:free' => ['Perplexity: Decider V1.3 (free)', ClassifierApi::TypesafeSystemOne, 'https://openrouter.ai/api/v1', 262_144, ['text', 'image'], 0.0, 0.0, 0.0, 0.0, 'compat' => ['imageInput' => 'state-image-urls', 'sendImageOptInHeader' => false]],
        'openrouter/respan/span-01' => ['Respan: Span-01', ClassifierApi::TypesafeSystemOne, 'https://openrouter.ai/api/v1', 4_096, ['text'], 0.02, 0.0, 0.0, 0.0, 'compat' => ['imageInput' => 'state-image-urls', 'sendImageOptInHeader' => false]],
        'openrouter/respan/span-01-lite' => ['Respan: Span-01 Lite', ClassifierApi::TypesafeSystemOne, 'https://openrouter.ai/api/v1', 4_096, ['text'], 0.0, 0.0, 0.0, 0.0, 'compat' => ['imageInput' => 'state-image-urls', 'sendImageOptInHeader' => false]],
        'openrouter/respan/span-01-lite:free' => ['Respan: Span-01 Lite (free)', ClassifierApi::TypesafeSystemOne, 'https://openrouter.ai/api/v1', 4_096, ['text'], 0.0, 0.0, 0.0, 0.0, 'compat' => ['imageInput' => 'state-image-urls', 'sendImageOptInHeader' => false]],
        'openrouter/respan/span-02' => ['Respan: Span-02', ClassifierApi::TypesafeSystemOne, 'https://openrouter.ai/api/v1', 131_072, ['text', 'image'], 0.01, 0.0, 0.0, 0.0, 'compat' => ['imageInput' => 'state-image-urls', 'sendImageOptInHeader' => false]],
        'openrouter/scaledown/classify-1' => ['ScaleDown: Classify-1', ClassifierApi::TypesafeSystemOne, 'https://openrouter.ai/api/v1', 1_000_000, ['text', 'image'], 0.04, 0.0, 0.0, 0.0, 'compat' => ['imageInput' => 'state-image-urls', 'sendImageOptInHeader' => false]],
        'openrouter/subquadratic/subq-snap-1.3' => ['Subquadratic: SubQ Snap 1.3', ClassifierApi::TypesafeSystemOne, 'https://openrouter.ai/api/v1', 393_216, ['text', 'image'], 0.02, 0.0, 0.02, 0.0, 'compat' => ['imageInput' => 'state-image-urls', 'sendImageOptInHeader' => false]],
        'openrouter/typesafe/jev-1.13' => ['TypeSafe: Jev 1.13', ClassifierApi::TypesafeSystemOne, 'https://openrouter.ai/api/v1', 262_144, ['text', 'image'], 0.042, 0.0, 0.0, 0.0, 'compat' => ['imageInput' => 'state-image-urls', 'sendImageOptInHeader' => false]],
        'openrouter/typesafe/jev-1.14' => ['TypeSafe: Jev 1.14', ClassifierApi::TypesafeSystemOne, 'https://openrouter.ai/api/v1', 262_144, ['text', 'image'], 0.042, 0.0, 0.0, 0.0, 'compat' => ['imageInput' => 'state-image-urls', 'sendImageOptInHeader' => false]],
        'openrouter/typesafe/jev-1.16' => ['TypeSafe: Jev 1.16', ClassifierApi::TypesafeSystemOne, 'https://openrouter.ai/api/v1', 262_144, ['text', 'image'], 0.042, 0.0, 0.0, 0.0, 'compat' => ['imageInput' => 'state-image-urls', 'sendImageOptInHeader' => false]],
        'openrouter/upstage/solar-decide' => ['Upstage: Solar Decide', ClassifierApi::TypesafeSystemOne, 'https://openrouter.ai/api/v1', 524_288, ['text'], 0.05, 0.0, 0.05, 0.0, 'compat' => ['imageInput' => 'state-image-urls', 'sendImageOptInHeader' => false]],
        'openrouter/upstage/solar-decide-flash' => ['Upstage: Solar Decide Flash', ClassifierApi::TypesafeSystemOne, 'https://openrouter.ai/api/v1', 524_288, ['text'], 0.05, 0.0, 0.05, 0.0, 'compat' => ['imageInput' => 'state-image-urls', 'sendImageOptInHeader' => false]],
        'openrouter/~google/gemini-decision-latest' => ['Google: Gemini Decision Latest', ClassifierApi::TypesafeSystemOne, 'https://openrouter.ai/api/v1', 262_144, ['text', 'image'], 0.1, 0.0, 0.0, 0.0, 'compat' => ['imageInput' => 'state-image-urls', 'sendImageOptInHeader' => false]],
        'openrouter/~liquid/d1-latest' => ['LiquidAI: d1 Latest', ClassifierApi::TypesafeSystemOne, 'https://openrouter.ai/api/v1', 65_536, ['text', 'image'], 0.02, 0.0, 0.0, 0.0, 'compat' => ['imageInput' => 'state-image-urls', 'sendImageOptInHeader' => false]],
        'openrouter/~liquid/d1-ultra-latest' => ['LiquidAI: d1-ultra Latest', ClassifierApi::TypesafeSystemOne, 'https://openrouter.ai/api/v1', 65_536, ['text', 'image'], 0.042, 0.0, 0.0, 0.0, 'compat' => ['imageInput' => 'state-image-urls', 'sendImageOptInHeader' => false]],
        'openrouter/~perplexity/guardian-decider-latest' => ['Perplexity: Guardian Decider Latest', ClassifierApi::TypesafeSystemOne, 'https://openrouter.ai/api/v1', 262_144, ['text', 'image'], 0.02, 0.0, 0.0, 0.0, 'compat' => ['imageInput' => 'state-image-urls', 'sendImageOptInHeader' => false]],
        'openrouter/~perplexity/pplx-decider-flash-latest:free' => ['Perplexity: Decider Flash Latest (free)', ClassifierApi::TypesafeSystemOne, 'https://openrouter.ai/api/v1', 262_144, ['text', 'image'], 0.0, 0.0, 0.0, 0.0, 'compat' => ['imageInput' => 'state-image-urls', 'sendImageOptInHeader' => false]],
        'openrouter/~perplexity/pplx-decider-latest' => ['Perplexity: Decider Latest', ClassifierApi::TypesafeSystemOne, 'https://openrouter.ai/api/v1', 262_144, ['text', 'image'], 0.02, 0.0, 0.0, 0.0, 'compat' => ['imageInput' => 'state-image-urls', 'sendImageOptInHeader' => false]],
        'openrouter/~perplexity/pplx-decider-latest:free' => ['Perplexity: Decider Latest (free)', ClassifierApi::TypesafeSystemOne, 'https://openrouter.ai/api/v1', 262_144, ['text', 'image'], 0.0, 0.0, 0.0, 0.0, 'compat' => ['imageInput' => 'state-image-urls', 'sendImageOptInHeader' => false]],
        'openrouter/~typesafe/jev-latest' => ['TypeSafe: Jev Latest', ClassifierApi::TypesafeSystemOne, 'https://openrouter.ai/api/v1', 262_144, ['text', 'image'], 0.042, 0.0, 0.0, 0.0, 'compat' => ['imageInput' => 'state-image-urls', 'sendImageOptInHeader' => false]],
        'typesafe/jev-latest' => ['Jev', ClassifierApi::TypesafeSystemOne, 'https://api.typesafe.ai/v1/', 64_000, ['text', 'image'], 0.0, 0.0, 0.0, 0.0, 'compat' => ['imageInput' => 'assets', 'sendImageOptInHeader' => true]],
        'vercel-ai-gateway/baseten/bison-1' => ['Bison-1', ClassifierApi::TypesafeSystemOne, 'https://ai-gateway.vercel.sh/typesafe/v1', 131_072, ['text'], 0.1, 0.0, 0.0, 0.0],
        'vercel-ai-gateway/baseten/elephant-1' => ['Elephant-1', ClassifierApi::TypesafeSystemOne, 'https://ai-gateway.vercel.sh/typesafe/v1', 16_384, ['text'], 0.035, 0.0, 0.0, 0.0],
        'vercel-ai-gateway/baseten/groundhog-1' => ['Groundhog-1', ClassifierApi::TypesafeSystemOne, 'https://ai-gateway.vercel.sh/typesafe/v1', 131_072, ['text'], 0.035, 0.0, 0.0, 0.0],
        'vercel-ai-gateway/baseten/joey-1' => ['Joey-1', ClassifierApi::TypesafeSystemOne, 'https://ai-gateway.vercel.sh/typesafe/v1', 16_384, ['text'], 0.01, 0.0, 0.0, 0.0],
        'vercel-ai-gateway/baseten/mammoth-1' => ['Mammoth-1', ClassifierApi::TypesafeSystemOne, 'https://ai-gateway.vercel.sh/typesafe/v1', 16_384, ['text'], 0.1, 0.0, 0.0, 0.0],
        'vercel-ai-gateway/convaiinnovations/laya' => ['Laya', ClassifierApi::TypesafeSystemOne, 'https://ai-gateway.vercel.sh/typesafe/v1', 8_192, ['text'], 0.0105, 0.0, 0.0, 0.0],
        'vercel-ai-gateway/google/gemini-decision-1' => ['Gemini Decision 1', ClassifierApi::TypesafeSystemOne, 'https://ai-gateway.vercel.sh/typesafe/v1', 262_144, ['text'], 0.1, 0.0, 0.0, 0.0],
        'vercel-ai-gateway/google/gemini-decision-2' => ['Gemini Decision 2', ClassifierApi::TypesafeSystemOne, 'https://ai-gateway.vercel.sh/typesafe/v1', 262_144, ['text'], 0.1, 0.0, 0.0, 0.0],
        'vercel-ai-gateway/heygen/heygen-decision-1' => ['HeyGen Decision 1', ClassifierApi::TypesafeSystemOne, 'https://ai-gateway.vercel.sh/typesafe/v1', 131_072, ['text'], 0.14, 0.0, 0.0, 0.0],
        'vercel-ai-gateway/heygen/heygen-decision-1-turbo' => ['HeyGen Decision 1 Turbo', ClassifierApi::TypesafeSystemOne, 'https://ai-gateway.vercel.sh/typesafe/v1', 262_144, ['text'], 0.09, 0.0, 0.0, 0.0],
        'vercel-ai-gateway/langchain/raven-1' => ['raven-1', ClassifierApi::TypesafeSystemOne, 'https://ai-gateway.vercel.sh/typesafe/v1', 5_000_000, ['text'], 0.0018, 0.0, 0.0, 0.0],
        'vercel-ai-gateway/liquid/d1.2' => ['Liquid d1.2', ClassifierApi::TypesafeSystemOne, 'https://ai-gateway.vercel.sh/typesafe/v1', 65_536, ['text'], 0.02, 0.0, 0.0, 0.0],
        'vercel-ai-gateway/liquid/d1.2-ultra' => ['Liquid d1.2 Ultra', ClassifierApi::TypesafeSystemOne, 'https://ai-gateway.vercel.sh/typesafe/v1', 65_536, ['text'], 0.042, 0.0, 0.0, 0.0],
        'vercel-ai-gateway/liquid/d1.3-ultra' => ['Liquid d1.3 Ultra', ClassifierApi::TypesafeSystemOne, 'https://ai-gateway.vercel.sh/typesafe/v1', 65_536, ['text'], 0.042, 0.0, 0.0, 0.0],
        'vercel-ai-gateway/microsoft/decision-1.1' => ['Decision-1.1', ClassifierApi::TypesafeSystemOne, 'https://ai-gateway.vercel.sh/typesafe/v1', 4_096, ['text'], 0.042, 0.0, 0.0, 0.0],
        'vercel-ai-gateway/microsoft/microsoft-decision-1' => ['Decision-1', ClassifierApi::TypesafeSystemOne, 'https://ai-gateway.vercel.sh/typesafe/v1', 32_768, ['text'], 0.042, 0.0, 0.0, 0.0],
        'vercel-ai-gateway/modaic/mo' => ['Mo', ClassifierApi::TypesafeSystemOne, 'https://ai-gateway.vercel.sh/typesafe/v1', 262_144, ['text'], 0.04, 0.0, 0.0, 0.0],
        'vercel-ai-gateway/nace-ai/drex-max-v2' => ['Drex Max v2', ClassifierApi::TypesafeSystemOne, 'https://ai-gateway.vercel.sh/typesafe/v1', 262_144, ['text'], 0.035, 0.0, 0.0, 0.0],
        'vercel-ai-gateway/nace-ai/drex-max-v2.5' => ['Drex Max v2.5', ClassifierApi::TypesafeSystemOne, 'https://ai-gateway.vercel.sh/typesafe/v1', 262_144, ['text'], 0.035, 0.0, 0.0, 0.0],
        'vercel-ai-gateway/openai/gpt-6-luna-decisions' => ['GPT-6 Luna Decisions', ClassifierApi::TypesafeSystemOne, 'https://ai-gateway.vercel.sh/typesafe/v1', 1_050_000, ['text'], 0.1, 0.0, 0.0, 0.0],
        'vercel-ai-gateway/parallel/parallel-decisions-fast' => ['Decisions Fast', ClassifierApi::TypesafeSystemOne, 'https://ai-gateway.vercel.sh/typesafe/v1', 32_000, ['text'], 0.0, 0.0, 0.0, 0.0],
        'vercel-ai-gateway/perplexity/pplx-decider-flash-v1.3' => ['Decider Flash V1.3', ClassifierApi::TypesafeSystemOne, 'https://ai-gateway.vercel.sh/typesafe/v1', 262_144, ['text'], 0.01, 0.0, 0.0, 0.0],
        'vercel-ai-gateway/perplexity/pplx-decider-v1.2' => ['Decider V1.2 27B', ClassifierApi::TypesafeSystemOne, 'https://ai-gateway.vercel.sh/typesafe/v1', 262_144, ['text'], 0.02, 0.0, 0.0, 0.0],
        'vercel-ai-gateway/perplexity/pplx-decider-v1.3' => ['Decider V1.3', ClassifierApi::TypesafeSystemOne, 'https://ai-gateway.vercel.sh/typesafe/v1', 262_144, ['text'], 0.02, 0.0, 0.0, 0.0],
        'vercel-ai-gateway/scaledown/scaledown-classify-1' => ['Classify-1', ClassifierApi::TypesafeSystemOne, 'https://ai-gateway.vercel.sh/typesafe/v1', 4_096, ['text'], 0.05, 0.0, 0.0, 0.0],
        'vercel-ai-gateway/subquadratic/subq-snap-1.3' => ['SubQ Snap 1.3', ClassifierApi::TypesafeSystemOne, 'https://ai-gateway.vercel.sh/typesafe/v1', 393_216, ['text'], 0.02, 0.0, 0.0, 0.0],
        'vercel-ai-gateway/typesafe-ai/jev' => ['Jev', ClassifierApi::TypesafeSystemOne, 'https://ai-gateway.vercel.sh/typesafe/v1', 32_000, ['text'], 0.042, 0.0, 0.0, 0.0],
        'vercel-ai-gateway/typesafe-ai/jev-1.13.0' => ['Jev 1.13.0', ClassifierApi::TypesafeSystemOne, 'https://ai-gateway.vercel.sh/typesafe/v1', 32_000, ['text'], 0.042, 0.0, 0.0, 0.0],
        'vercel-ai-gateway/typesafe-ai/jev-1.14.0' => ['Jev 1.14.0', ClassifierApi::TypesafeSystemOne, 'https://ai-gateway.vercel.sh/typesafe/v1', 32_000, ['text'], 0.042, 0.0, 0.0, 0.0],
        'vercel-ai-gateway/typesafe-ai/jev-1.16.0' => ['Jev 1.16.0', ClassifierApi::TypesafeSystemOne, 'https://ai-gateway.vercel.sh/typesafe/v1', 32_000, ['text'], 0.042, 0.0, 0.0, 0.0],
        // <<< generated
    ];

    /**
     * Every built-in image model, keyed `provider/id` — upstream's `IMAGE_MODELS`: OpenRouter's
     * `?output_modalities=image` listing (`buildOpenRouterCatalog()`), each model whose output
     * modalities include `image`, on `openrouter-images` (`POST /images`) when its `endpoints` list
     * only that one, else on `openrouter-chat-images`.
     *
     * Each row is `[name, api, baseUrl, input, output, $in, $out, $cacheRead, $cacheWrite]`, and
     * `'imageOutput' => $rate` when OpenRouter prices image tokens apart (`openRouterImageCost()`); the
     * `inputLimits` are `applyImageInputMetadata()`'s, worked out from `input` (`inputLimits()`).
     *
     * @var array<string, array{0: string, 1: ImageApi, 2: string, 3: list<string>, 4: list<string>, 5: float, 6: float, 7: float, 8: float, imageOutput?: float}>
     */
    private const array IMAGE_MODELS = [
        // >>> generated from models.dev — rewritten by scripts/generate-models.php
        'openrouter/black-forest-labs/flux-3-1-image' => ['Black Forest Labs: FLUX 3.1 Image', ImageApi::OpenRouterImages, 'https://openrouter.ai/api/v1', ['text', 'image'], ['image'], 0.0, 0.0, 0.0, 0.0, 'imageOutput' => 3.592814],
        'openrouter/black-forest-labs/flux-3-image' => ['Black Forest Labs: FLUX 3 Image', ImageApi::OpenRouterImages, 'https://openrouter.ai/api/v1', ['text', 'image'], ['image'], 0.0, 0.0, 0.0, 0.0, 'imageOutput' => 9.820359],
        'openrouter/black-forest-labs/flux-3-image-klein' => ['Black Forest Labs: FLUX 3 Image Klein', ImageApi::OpenRouterImages, 'https://openrouter.ai/api/v1', ['text', 'image'], ['image'], 0.0, 0.0, 0.0, 0.0, 'imageOutput' => 1.916168],
        'openrouter/black-forest-labs/flux.2-flex' => ['Black Forest Labs: FLUX.2 Flex', ImageApi::OpenRouterImages, 'https://openrouter.ai/api/v1', ['text', 'image'], ['image'], 0.0, 0.0, 0.0, 0.0, 'imageOutput' => 14.648438],
        'openrouter/black-forest-labs/flux.2-klein-4b' => ['Black Forest Labs: FLUX.2 Klein 4B', ImageApi::OpenRouterImages, 'https://openrouter.ai/api/v1', ['text', 'image'], ['image'], 0.0, 0.0, 0.0, 0.0, 'imageOutput' => 3.417969],
        'openrouter/black-forest-labs/flux.2-max' => ['Black Forest Labs: FLUX.2 Max', ImageApi::OpenRouterImages, 'https://openrouter.ai/api/v1', ['text', 'image'], ['image'], 0.0, 0.0, 0.0, 0.0, 'imageOutput' => 17.089844],
        'openrouter/black-forest-labs/flux.2-pro' => ['Black Forest Labs: FLUX.2 Pro', ImageApi::OpenRouterImages, 'https://openrouter.ai/api/v1', ['text', 'image'], ['image'], 0.0, 0.0, 0.0, 0.0, 'imageOutput' => 7.324219],
        'openrouter/bytedance-seed/seedream-4.5' => ['ByteDance Seed: Seedream 4.5', ImageApi::OpenRouterImages, 'https://openrouter.ai/api/v1', ['image', 'text'], ['image'], 0.0, 0.0, 0.0, 0.0, 'imageOutput' => 9.580838],
        'openrouter/bytedance-seed/seedream-5-0-flash' => ['ByteDance Seed: Seedream 5.0 Flash', ImageApi::OpenRouterImages, 'https://openrouter.ai/api/v1', ['text', 'image'], ['image'], 0.0, 0.0, 0.0, 0.0, 'imageOutput' => 4.311377],
        'openrouter/bytedance-seed/seedream-5-0-lite' => ['ByteDance Seed: Seedream 5.0 Lite', ImageApi::OpenRouterImages, 'https://openrouter.ai/api/v1', ['text', 'image'], ['image'], 0.0, 0.0, 0.0, 0.0, 'imageOutput' => 8.383234],
        'openrouter/bytedance-seed/seedream-5-0-pro' => ['ByteDance Seed: Seedream 5.0 Pro', ImageApi::OpenRouterImages, 'https://openrouter.ai/api/v1', ['text', 'image'], ['image'], 0.0, 0.0, 0.0, 0.0, 'imageOutput' => 10.778443],
        'openrouter/bytedance-seed/seedream-5-5' => ['ByteDance Seed: Seedream 5.5', ImageApi::OpenRouterImages, 'https://openrouter.ai/api/v1', ['text', 'image'], ['image'], 0.0, 0.0, 0.0, 0.0, 'imageOutput' => 4.790419],
        'openrouter/google/gemini-2.5-flash-image' => ['Google: Nano Banana (Gemini 2.5 Flash Image)', ImageApi::OpenRouterChatImages, 'https://openrouter.ai/api/v1', ['image', 'text'], ['image', 'text'], 0.3, 2.5, 0.03, 0.083333, 'imageOutput' => 30.0],
        'openrouter/google/gemini-3-pro-image' => ['Google: Nano Banana Pro (Gemini 3 Pro Image)', ImageApi::OpenRouterChatImages, 'https://openrouter.ai/api/v1', ['image', 'text'], ['image', 'text'], 2.0, 12.0, 0.2, 0.375, 'imageOutput' => 120.0],
        'openrouter/google/gemini-3.1-flash-image' => ['Google: Nano Banana 2 (Gemini 3.1 Flash Image)', ImageApi::OpenRouterChatImages, 'https://openrouter.ai/api/v1', ['image', 'text'], ['image', 'text'], 0.5, 3.0, 0.0, 0.0, 'imageOutput' => 60.0],
        'openrouter/google/gemini-3.1-flash-lite-image' => ['Google: Nano Banana 2 Lite (Gemini 3.1 Flash Lite Image)', ImageApi::OpenRouterChatImages, 'https://openrouter.ai/api/v1', ['image', 'text'], ['image', 'text'], 0.25, 1.5, 0.0, 0.0, 'imageOutput' => 30.0],
        'openrouter/google/gemini-3.1-flash-lite-image:batch' => ['Google: Nano Banana 2 Lite (Gemini 3.1 Flash Lite Image) (batch)', ImageApi::OpenRouterChatImages, 'https://openrouter.ai/api/v1', ['image', 'text'], ['image', 'text'], 0.125, 0.75, 0.0125, 0.0, 'imageOutput' => 15.0],
        'openrouter/google/gemini-nano-banana-2.1' => ['Google: Nano Banana 2.1', ImageApi::OpenRouterChatImages, 'https://openrouter.ai/api/v1', ['image', 'text'], ['image', 'text'], 1.5, 7.5, 0.0, 0.0, 'imageOutput' => 30.0],
        'openrouter/google/gemini-nano-banana-2.1:batch' => ['Google: Nano Banana 2.1 (batch)', ImageApi::OpenRouterChatImages, 'https://openrouter.ai/api/v1', ['image', 'text'], ['image', 'text'], 0.75, 3.75, 0.075, 0.0, 'imageOutput' => 15.0],
        'openrouter/google/gemini-nano-banana-3' => ['Google: Nano Banana 3', ImageApi::OpenRouterChatImages, 'https://openrouter.ai/api/v1', ['image', 'text'], ['image', 'text'], 1.5, 7.5, 0.0, 0.0, 'imageOutput' => 30.0],
        'openrouter/google/gemini-nano-banana-3:batch' => ['Google: Nano Banana 3 (batch)', ImageApi::OpenRouterChatImages, 'https://openrouter.ai/api/v1', ['image', 'text'], ['image', 'text'], 0.75, 3.75, 0.075, 0.0, 'imageOutput' => 15.0],
        'openrouter/krea/k3-edit' => ['Krea: K3 Edit', ImageApi::OpenRouterImages, 'https://openrouter.ai/api/v1', ['text', 'image'], ['image'], 0.0, 0.0, 0.0, 0.0, 'imageOutput' => 14.371257],
        'openrouter/krea/krea-2-large' => ['Krea: Krea 2 Large', ImageApi::OpenRouterImages, 'https://openrouter.ai/api/v1', ['text', 'image'], ['image'], 0.0, 0.0, 0.0, 0.0, 'imageOutput' => 14.371257],
        'openrouter/krea/krea-2-medium' => ['Krea: Krea 2 Medium', ImageApi::OpenRouterImages, 'https://openrouter.ai/api/v1', ['text', 'image'], ['image'], 0.0, 0.0, 0.0, 0.0, 'imageOutput' => 7.185629],
        'openrouter/krea/krea-2-medium-turbo' => ['Krea: Krea 2 Medium Turbo', ImageApi::OpenRouterImages, 'https://openrouter.ai/api/v1', ['text', 'image'], ['image'], 0.0, 0.0, 0.0, 0.0, 'imageOutput' => 3.592814],
        'openrouter/meta/muse-image' => ['Meta: Muse Image', ImageApi::OpenRouterImages, 'https://openrouter.ai/api/v1', ['text', 'image'], ['image'], 0.0, 0.0, 0.0, 0.0, 'imageOutput' => 2.39521],
        'openrouter/meta/muse-image-2' => ['Meta: Muse Image 2', ImageApi::OpenRouterImages, 'https://openrouter.ai/api/v1', ['text', 'image'], ['image'], 0.0, 0.0, 0.0, 0.0, 'imageOutput' => 2.39521],
        'openrouter/microsoft/mai-image-2.6' => ['Microsoft AI: MAI-Image-2.6', ImageApi::OpenRouterImages, 'https://openrouter.ai/api/v1', ['text', 'image'], ['image'], 5.0, 0.0, 0.0, 0.0, 'imageOutput' => 38.0],
        'openrouter/microsoft/mai-image-2.6-flash' => ['Microsoft AI: MAI-Image-2.6 Flash', ImageApi::OpenRouterImages, 'https://openrouter.ai/api/v1', ['text', 'image'], ['image'], 1.75, 0.0, 0.0, 0.0, 'imageOutput' => 19.0],
        'openrouter/microsoft/mai-image-2.7' => ['Microsoft AI: MAI-Image-2.7', ImageApi::OpenRouterImages, 'https://openrouter.ai/api/v1', ['text', 'image'], ['image'], 5.0, 0.0, 0.0, 0.0, 'imageOutput' => 34.0],
        'openrouter/microsoft/mai-image-2.7-flash' => ['Microsoft AI: MAI-Image-2.7 Flash', ImageApi::OpenRouterImages, 'https://openrouter.ai/api/v1', ['text', 'image'], ['image'], 1.75, 0.0, 0.0, 0.0, 'imageOutput' => 10.0],
        'openrouter/minimax/minimax-h3-image' => ['MiniMax: MiniMax H3 Image', ImageApi::OpenRouterImages, 'https://openrouter.ai/api/v1', ['text', 'image'], ['image'], 2.3, 0.0, 0.0, 0.0, 'imageOutput' => 3.8],
        'openrouter/minimax/minimax-h3-image-highspeed' => ['MiniMax: MiniMax H3 Image Highspeed', ImageApi::OpenRouterImages, 'https://openrouter.ai/api/v1', ['text', 'image'], ['image'], 2.3, 0.0, 0.0, 0.0, 'imageOutput' => 7.6],
        'openrouter/openai/gpt-5.4-image-2' => ['OpenAI: GPT-5.4 Image 2', ImageApi::OpenRouterChatImages, 'https://openrouter.ai/api/v1', ['image', 'text'], ['image', 'text'], 8.0, 15.0, 2.0, 0.0, 'imageOutput' => 30.0],
        'openrouter/openai/gpt-image-2' => ['OpenAI: GPT Image 2', ImageApi::OpenRouterImages, 'https://openrouter.ai/api/v1', ['text', 'image'], ['image'], 8.0, 8.0, 2.0, 0.0, 'imageOutput' => 30.0],
        'openrouter/openai/gpt-image-2.5-flare' => ['OpenAI: GPT Image 2.5 Flare', ImageApi::OpenRouterImages, 'https://openrouter.ai/api/v1', ['text', 'image'], ['image'], 8.0, 8.0, 2.0, 0.0, 'imageOutput' => 30.0],
        'openrouter/openai/gpt-image-2.5-flare:batch' => ['OpenAI: GPT Image 2.5 Flare (batch)', ImageApi::OpenRouterChatImages, 'https://openrouter.ai/api/v1', ['text', 'image'], ['image'], 4.0, 4.0, 1.0, 4.0, 'imageOutput' => 15.0],
        'openrouter/openai/gpt-image-2.5-sunburst' => ['OpenAI: GPT Image 2.5 Sunburst', ImageApi::OpenRouterImages, 'https://openrouter.ai/api/v1', ['text', 'image'], ['image'], 8.0, 8.0, 2.0, 0.0, 'imageOutput' => 30.0],
        'openrouter/openai/gpt-image-2.5-sunburst:batch' => ['OpenAI: GPT Image 2.5 Sunburst (batch)', ImageApi::OpenRouterChatImages, 'https://openrouter.ai/api/v1', ['text', 'image'], ['image'], 4.0, 4.0, 1.0, 4.0, 'imageOutput' => 15.0],
        'openrouter/openai/gpt-image-2.6-flare' => ['OpenAI: GPT Image 2.6 Flare', ImageApi::OpenRouterImages, 'https://openrouter.ai/api/v1', ['text', 'image'], ['image'], 8.0, 8.0, 2.0, 10.0, 'imageOutput' => 30.0],
        'openrouter/openai/gpt-image-2.6-flare:batch' => ['OpenAI: GPT Image 2.6 Flare (batch)', ImageApi::OpenRouterChatImages, 'https://openrouter.ai/api/v1', ['text', 'image'], ['image'], 4.0, 4.0, 1.0, 5.0, 'imageOutput' => 15.0],
        'openrouter/openai/gpt-image-2.6-sunburst' => ['OpenAI: GPT Image 2.6 Sunburst', ImageApi::OpenRouterImages, 'https://openrouter.ai/api/v1', ['text', 'image'], ['image'], 8.0, 8.0, 2.0, 10.0, 'imageOutput' => 30.0],
        'openrouter/openai/gpt-image-2.6-sunburst:batch' => ['OpenAI: GPT Image 2.6 Sunburst (batch)', ImageApi::OpenRouterChatImages, 'https://openrouter.ai/api/v1', ['text', 'image'], ['image'], 4.0, 4.0, 1.0, 5.0, 'imageOutput' => 15.0],
        'openrouter/openrouter/auto' => ['Auto Router', ImageApi::OpenRouterChatImages, 'https://openrouter.ai/api/v1', ['text', 'image'], ['text', 'image'], 0.0, 0.0, 0.0, 0.0],
        'openrouter/openrouter/auto-beta' => ['Auto Router (Beta)', ImageApi::OpenRouterChatImages, 'https://openrouter.ai/api/v1', ['text', 'image'], ['text', 'image'], 0.0, 0.0, 0.0, 0.0],
        'openrouter/openrouter/auto-code' => ['Auto Code', ImageApi::OpenRouterChatImages, 'https://openrouter.ai/api/v1', ['text', 'image'], ['text', 'image'], 0.0, 0.0, 0.0, 0.0],
        'openrouter/qwen/qwen-image-2.1-pro' => ['Qwen: Qwen Image 2.1 Pro', ImageApi::OpenRouterImages, 'https://openrouter.ai/api/v1', ['text', 'image'], ['image'], 0.0, 0.0, 0.0, 0.0, 'imageOutput' => 11.017964],
        'openrouter/qwen/qwen-image-2.1-turbo' => ['Qwen: Qwen Image 2.1 Turbo', ImageApi::OpenRouterImages, 'https://openrouter.ai/api/v1', ['text', 'image'], ['image'], 0.0, 0.0, 0.0, 0.0, 'imageOutput' => 4.407186],
        'openrouter/qwen/qwen-image-3' => ['Qwen: Qwen Image 3', ImageApi::OpenRouterImages, 'https://openrouter.ai/api/v1', ['text', 'image'], ['image'], 0.0, 0.0, 0.0, 0.0, 'imageOutput' => 7.185629],
        'openrouter/qwen/qwen-image-3-pro' => ['Qwen: Qwen Image 3 Pro', ImageApi::OpenRouterImages, 'https://openrouter.ai/api/v1', ['text', 'image'], ['image'], 0.0, 0.0, 0.0, 0.0, 'imageOutput' => 9.580838],
        'openrouter/recraft/recraft-v3' => ['Recraft: Recraft V3', ImageApi::OpenRouterImages, 'https://openrouter.ai/api/v1', ['text', 'image'], ['image'], 0.0, 0.0, 0.0, 0.0, 'imageOutput' => 9.580838],
        'openrouter/recraft/recraft-v4' => ['Recraft: Recraft V4', ImageApi::OpenRouterImages, 'https://openrouter.ai/api/v1', ['text', 'image'], ['image'], 0.0, 0.0, 0.0, 0.0, 'imageOutput' => 9.580838],
        'openrouter/recraft/recraft-v4-pro' => ['Recraft: Recraft V4 Pro', ImageApi::OpenRouterImages, 'https://openrouter.ai/api/v1', ['text', 'image'], ['image'], 0.0, 0.0, 0.0, 0.0, 'imageOutput' => 59.88024],
        'openrouter/recraft/recraft-v4-pro-vector' => ['Recraft: Recraft V4 Pro Vector', ImageApi::OpenRouterImages, 'https://openrouter.ai/api/v1', ['text', 'image'], ['image'], 0.0, 0.0, 0.0, 0.0, 'imageOutput' => 71.856287],
        'openrouter/recraft/recraft-v4-styles' => ['Recraft: Recraft V4 Styles', ImageApi::OpenRouterImages, 'https://openrouter.ai/api/v1', ['text', 'image'], ['image'], 0.0, 0.0, 0.0, 0.0, 'imageOutput' => 8.383234],
        'openrouter/recraft/recraft-v4-styles-pro' => ['Recraft: Recraft V4 Styles Pro', ImageApi::OpenRouterImages, 'https://openrouter.ai/api/v1', ['text', 'image'], ['image'], 0.0, 0.0, 0.0, 0.0, 'imageOutput' => 23.952096],
        'openrouter/recraft/recraft-v4-styles-pro-vector' => ['Recraft: Recraft V4 Styles Pro Vector', ImageApi::OpenRouterImages, 'https://openrouter.ai/api/v1', ['text', 'image'], ['image'], 0.0, 0.0, 0.0, 0.0, 'imageOutput' => 28.742515],
        'openrouter/recraft/recraft-v4-styles-vector' => ['Recraft: Recraft V4 Styles Vector', ImageApi::OpenRouterImages, 'https://openrouter.ai/api/v1', ['text', 'image'], ['image'], 0.0, 0.0, 0.0, 0.0, 'imageOutput' => 11.976048],
        'openrouter/recraft/recraft-v4-vector' => ['Recraft: Recraft V4 Vector', ImageApi::OpenRouterImages, 'https://openrouter.ai/api/v1', ['text', 'image'], ['image'], 0.0, 0.0, 0.0, 0.0, 'imageOutput' => 19.161677],
        'openrouter/recraft/recraft-v4.1' => ['Recraft: Recraft V4.1', ImageApi::OpenRouterImages, 'https://openrouter.ai/api/v1', ['text', 'image'], ['image'], 0.0, 0.0, 0.0, 0.0, 'imageOutput' => 8.383234],
        'openrouter/recraft/recraft-v4.1-flash' => ['Recraft: Recraft V4.1 Flash', ImageApi::OpenRouterImages, 'https://openrouter.ai/api/v1', ['text'], ['image'], 0.0, 0.0, 0.0, 0.0, 'imageOutput' => 1.676647],
        'openrouter/recraft/recraft-v4.1-flash-v2' => ['Recraft: Recraft V4.1 Flash V2', ImageApi::OpenRouterImages, 'https://openrouter.ai/api/v1', ['text'], ['image'], 0.0, 0.0, 0.0, 0.0, 'imageOutput' => 1.676647],
        'openrouter/recraft/recraft-v4.1-pro' => ['Recraft: Recraft V4.1 Pro', ImageApi::OpenRouterImages, 'https://openrouter.ai/api/v1', ['text', 'image'], ['image'], 0.0, 0.0, 0.0, 0.0, 'imageOutput' => 50.299401],
        'openrouter/recraft/recraft-v4.1-pro-vector' => ['Recraft: Recraft V4.1 Pro Vector', ImageApi::OpenRouterImages, 'https://openrouter.ai/api/v1', ['text', 'image'], ['image'], 0.0, 0.0, 0.0, 0.0, 'imageOutput' => 71.856287],
        'openrouter/recraft/recraft-v4.1-utility' => ['Recraft: Recraft V4.1 Utility', ImageApi::OpenRouterImages, 'https://openrouter.ai/api/v1', ['text', 'image'], ['image'], 0.0, 0.0, 0.0, 0.0, 'imageOutput' => 8.383234],
        'openrouter/recraft/recraft-v4.1-utility-pro' => ['Recraft: Recraft V4.1 Utility Pro', ImageApi::OpenRouterImages, 'https://openrouter.ai/api/v1', ['text', 'image'], ['image'], 0.0, 0.0, 0.0, 0.0, 'imageOutput' => 50.299401],
        'openrouter/recraft/recraft-v4.1-vector' => ['Recraft: Recraft V4.1 Vector', ImageApi::OpenRouterImages, 'https://openrouter.ai/api/v1', ['text', 'image'], ['image'], 0.0, 0.0, 0.0, 0.0, 'imageOutput' => 19.161677],
        'openrouter/recraft/remove-background' => ['Recraft: Remove Background', ImageApi::OpenRouterImages, 'https://openrouter.ai/api/v1', ['image'], ['image'], 0.0, 0.0, 0.0, 0.0, 'imageOutput' => 2.39521],
        'openrouter/sourceful/riverflow-v2-fast' => ['Sourceful: Riverflow V2 Fast', ImageApi::OpenRouterImages, 'https://openrouter.ai/api/v1', ['text', 'image'], ['image'], 0.0, 0.0, 0.0, 0.0, 'imageOutput' => 4.790419],
        'openrouter/sourceful/riverflow-v2-pro' => ['Sourceful: Riverflow V2 Pro', ImageApi::OpenRouterImages, 'https://openrouter.ai/api/v1', ['text', 'image'], ['image'], 0.0, 0.0, 0.0, 0.0, 'imageOutput' => 35.928144],
        'openrouter/sourceful/riverflow-v2.5-fast' => ['Sourceful: Riverflow V2.5 Fast', ImageApi::OpenRouterImages, 'https://openrouter.ai/api/v1', ['text', 'image'], ['image'], 0.0, 0.0, 0.0, 0.0, 'imageOutput' => 4.550898],
        'openrouter/sourceful/riverflow-v2.5-pro' => ['Sourceful: Riverflow V2.5 Pro', ImageApi::OpenRouterImages, 'https://openrouter.ai/api/v1', ['text', 'image'], ['image'], 0.0, 0.0, 0.0, 0.0, 'imageOutput' => 31.137725],
        'openrouter/sourceful/riverflow-v2.6-pro' => ['Sourceful: Riverflow V2.6 Pro', ImageApi::OpenRouterImages, 'https://openrouter.ai/api/v1', ['text', 'image'], ['image'], 0.0, 0.0, 0.0, 0.0, 'imageOutput' => 31.137725],
        'openrouter/sourceful/riverflow-v2.7-pro' => ['Sourceful: Riverflow V2.7 Pro', ImageApi::OpenRouterImages, 'https://openrouter.ai/api/v1', ['text', 'image'], ['image'], 0.0, 0.0, 0.0, 0.0, 'imageOutput' => 31.137725],
        'openrouter/tencent/hy-image-v3.5-preview' => ['Tencent: Hy Image 3.5 Preview', ImageApi::OpenRouterImages, 'https://openrouter.ai/api/v1', ['text', 'image'], ['image'], 0.0, 0.0, 0.0, 0.0, 'imageOutput' => 1.6],
        'openrouter/tencent/hy-world-2.1-panorama' => ['Tencent: HY-World 2.1 Panorama', ImageApi::OpenRouterImages, 'https://openrouter.ai/api/v1', ['text'], ['image'], 0.0, 0.0, 0.0, 0.0, 'imageOutput' => 1.6],
        'openrouter/x-ai/grok-imagine-image-2.0' => ['xAI: Grok Imagine Image 2.0', ImageApi::OpenRouterImages, 'https://openrouter.ai/api/v1', ['text', 'image'], ['image'], 0.0, 0.0, 0.0, 0.0, 'imageOutput' => 9.580838],
        'openrouter/x-ai/grok-imagine-image-2.0:batch' => ['xAI: Grok Imagine Image 2.0 (batch)', ImageApi::OpenRouterChatImages, 'https://openrouter.ai/api/v1', ['text', 'image'], ['image'], 0.0, 0.0, 0.0, 0.0, 'imageOutput' => 9.580838],
        // <<< generated
    ];

    /**
     * The rest of upstream's built-in providers that speak an API pig already speaks
     * (`openai-completions`, `anthropic-messages`, `openai-responses`, `google-generative-ai`), in
     * the order `providers/all.ts`' `builtinProviders()` lists them: provider => its table, and its
     * base URL per API — the `baseUrl` upstream's generator writes on every row of that provider and
     * API (`providers/<id>.ts` names the same one as the provider's own).
     *
     * One table per provider, every table the same shape: the nine columns, with an api column after
     * the name in the four whose provider serves more than one API (Fireworks, both OpenCodes,
     * OpenRouter), as Copilot's and Azure's tables have. A row says only what the catalogue said
     * about the model; everything upstream's generator works out from the provider and the id — the
     * compat, the level-map rules, the image limits — is `addCatalogueModels()`'s, the way it is
     * `table()`'s for the tables above. The keys a row may carry besides the columns:
     *
     * - `thinkingLevelMap`: the map the generator built for the row before its metadata passes
     *   (OpenRouter's from its `reasoning` field, Baseten's, Together's, the Token Plans', z.ai's,
     *   Google's on OpenCode, a hand-added row's own);
     * - `effortLevelMap`: models.dev's verified efforts, for `applyModelsDevReasoningOptionMetadata()`;
     * - `tiers`: the cost tiers;
     * - `supportsToggle` / `supportsEffort`: models.dev lists a `toggle` / an `effort` reasoning option,
     *   which Baseten's and Fireworks' compat and Fireworks' level map are decided by;
     * - `cacheControlFormat`: an OpenCode model models.dev serves through `@ai-sdk/alibaba`.
     *
     * **The rows were written from upstream's published catalogue** (`@earendil-works/pi-ai` 1.1.0),
     * because neither models.dev nor OpenRouter's, Vercel's or NVIDIA's model lists were reachable to
     * regenerate. That catalogue is the generator's *output*, after its metadata passes, so a row
     * written from it carries the level map the model ended with wherever the id rules alone do not
     * give it back — models.dev's efforts already merged in, under `thinkingLevelMap` — and carries no
     * `effortLevelMap`; the toggle/effort flags are read back off the compat it ended with. The next
     * regeneration writes each key from its source.
     */
    private const array CATALOGUE_PROVIDERS = [
        'ant-ling' => [self::ANT_LING_MODELS, ['openai-completions' => 'https://api.ant-ling.com/v1']],
        'baseten' => [self::BASETEN_MODELS, ['openai-completions' => 'https://inference.baseten.co/v1']],
        // `{CLOUDFLARE_ACCOUNT_ID}` and `{CLOUDFLARE_GATEWAY_ID}` are filled in per request
        // (`Providers\Cloudflare`); see `api/cloudflare.ts` for what each endpoint is.
        'cloudflare-ai-gateway' => [self::CLOUDFLARE_AI_GATEWAY_MODELS, [
            'anthropic-messages' => \Pig\Ai\Providers\Cloudflare::CLOUDFLARE_AI_GATEWAY_ANTHROPIC_BASE_URL,
            'openai-completions' => \Pig\Ai\Providers\Cloudflare::CLOUDFLARE_AI_GATEWAY_COMPAT_BASE_URL,
            'openai-responses' => \Pig\Ai\Providers\Cloudflare::CLOUDFLARE_AI_GATEWAY_OPENAI_BASE_URL,
        ]],
        'cloudflare-workers-ai' => [self::CLOUDFLARE_WORKERS_AI_MODELS, ['openai-completions' => \Pig\Ai\Providers\Cloudflare::CLOUDFLARE_WORKERS_AI_BASE_URL]],
        'deepseek' => [self::DEEPSEEK_MODELS, ['openai-completions' => 'https://api.deepseek.com']],
        'fireworks' => [self::FIREWORKS_MODELS, [
            // "Fireworks Anthropic-compatible API - SDK appends /v1/messages."
            'anthropic-messages' => 'https://api.fireworks.ai/inference',
            'openai-completions' => 'https://api.fireworks.ai/inference/v1',
        ]],
        // The Google AI Ultra plan's Interactions API (`Providers\GoogleInteractions`), signed in with
        // pig's own Google client (`Utils\Oauth\GoogleAiUltra`).
        'google-ai-ultra' => [self::GOOGLE_AI_ULTRA_MODELS, ['google-interactions' => 'https://generativelanguage.googleapis.com/v1beta']],
        'huggingface' => [self::HUGGINGFACE_MODELS, ['openai-completions' => 'https://router.huggingface.co/v1']],
        // "Kimi Coding uses Chat Completions, the same protocol as the official Kimi Code client"
        // (upstream #10720) — a `models.json` override of this base URL must include `/v1`.
        'kimi-coding' => [self::KIMI_CODING_MODELS, ['openai-completions' => 'https://api.kimi.com/coding/v1']],
        'meta' => [self::META_MODELS, ['openai-responses' => 'https://api.meta.ai/v1']],
        // "MiniMax's Anthropic-compatible API - SDK appends /v1/messages"
        'minimax' => [self::MINIMAX_MODELS, ['anthropic-messages' => 'https://api.minimax.io/anthropic']],
        'minimax-cn' => [self::MINIMAX_CN_MODELS, ['anthropic-messages' => 'https://api.minimaxi.com/anthropic']],
        'moonshotai' => [self::MOONSHOTAI_MODELS, ['openai-completions' => 'https://api.moonshot.ai/v1']],
        'moonshotai-cn' => [self::MOONSHOTAI_CN_MODELS, ['openai-completions' => 'https://api.moonshot.cn/v1']],
        'nvidia' => [self::NVIDIA_MODELS, ['openai-completions' => 'https://integrate.api.nvidia.com/v1']],
        // The documented protocol-specific endpoints, which models.dev also lists per model (upstream
        // #11434): "Anthropic SDK appends /v1/messages to baseURL", so Messages is `/anthropic`; both
        // OpenAI APIs are under `/openai/v1`, Gemini under `/google/v1beta`. The `inference` endpoints,
        // not `zen`: "/zen/go has no Gemini route (404)".
        'opencode' => [self::OPENCODE_MODELS, [
            'anthropic-messages' => 'https://opencode.ai/inference/anthropic',
            'google-generative-ai' => 'https://opencode.ai/inference/google/v1beta',
            'openai-completions' => 'https://opencode.ai/inference/openai/v1',
            'openai-responses' => 'https://opencode.ai/inference/openai/v1',
        ]],
        'opencode-go' => [self::OPENCODE_GO_MODELS, [
            'anthropic-messages' => 'https://opencode.ai/inference/go/anthropic',
            'google-generative-ai' => 'https://opencode.ai/inference/go/google/v1beta',
            'openai-completions' => 'https://opencode.ai/inference/go/openai/v1',
            'openai-responses' => 'https://opencode.ai/inference/go/openai/v1',
        ]],
        // `buildOpenRouterCatalog()`: `anthropic/…` models and the `~anthropic/claude-*-latest` aliases (but
        // not `:batch` ones) on the Messages API.
        'openrouter' => [self::OPENROUTER_MODELS, [
            'anthropic-messages' => 'https://openrouter.ai/api',
            'openai-completions' => 'https://openrouter.ai/api/v1',
        ]],
        'qwen-token-plan' => [self::QWEN_TOKEN_PLAN_MODELS, ['openai-completions' => 'https://token-plan.maas.qwencloudapi.com/compatible-mode/v1']],
        'qwen-token-plan-cn' => [self::QWEN_TOKEN_PLAN_CN_MODELS, ['openai-completions' => 'https://token-plan.maas.qianwenaiapi.com/compatible-mode/v1']],
        'qwen-token-plan-individual' => [self::QWEN_TOKEN_PLAN_INDIVIDUAL_MODELS, ['openai-completions' => 'https://token-plan.maas.qwencloudapi.com/compatible-mode/v1']],
        'qwen-token-plan-individual-cn' => [self::QWEN_TOKEN_PLAN_INDIVIDUAL_CN_MODELS, ['openai-completions' => 'https://token-plan.maas.qianwenaiapi.com/compatible-mode/v1']],
        'together' => [self::TOGETHER_MODELS, ['openai-completions' => 'https://api.together.ai/v1']],
        'vercel-ai-gateway' => [self::VERCEL_AI_GATEWAY_MODELS, ['anthropic-messages' => 'https://ai-gateway.vercel.sh']],
        'xiaomi' => [self::XIAOMI_MODELS, ['openai-completions' => 'https://api.xiaomimimo.com/v1']],
        'xiaomi-token-plan-ams' => [self::XIAOMI_TOKEN_PLAN_AMS_MODELS, ['openai-completions' => 'https://token-plan-ams.xiaomimimo.com/v1']],
        'xiaomi-token-plan-cn' => [self::XIAOMI_TOKEN_PLAN_CN_MODELS, ['openai-completions' => 'https://token-plan-cn.xiaomimimo.com/v1']],
        'xiaomi-token-plan-sgp' => [self::XIAOMI_TOKEN_PLAN_SGP_MODELS, ['openai-completions' => 'https://token-plan-sgp.xiaomimimo.com/v1']],
        'zai-coding-cn' => [self::ZAI_CODING_CN_MODELS, ['openai-completions' => 'https://open.bigmodel.cn/api/coding/paas/v4']],
    ];

    /** Upstream's generator `NVIDIA_HEADERS`, on every NVIDIA row. */
    private const array NVIDIA_HEADERS = ['NVCF-POLL-SECONDS' => '3600'];

    /**
     * Upstream's generator `TOGETHER_REASONING_EFFORT_MODELS` and
     * `TOGETHER_TOGGLE_REASONING_EFFORT_MODELS`, which pick a Together model's compat
     * (`getTogetherCompat()`) — the level maps they pick are the generator's, written into the rows.
     */
    private const array TOGETHER_REASONING_EFFORT_MODELS = ['openai/gpt-oss-20b', 'openai/gpt-oss-120b'];

    private const array TOGETHER_TOGGLE_REASONING_EFFORT_MODELS = ['deepseek-ai/DeepSeek-V4-Pro-0813'];

    /**
     * Upstream's generator `FIREWORKS_ADAPTIVE_THINKING_FALLBACK_MODELS`: "Verified against Fireworks
     * Messages raw_output on 2026-09-10 (#9323). Fall back to verified support when models.dev omits
     * effort metadata; this is not an allowlist. Any Fireworks Messages model advertising effort uses
     * adaptive thinking."
     */
    private const array FIREWORKS_ADAPTIVE_THINKING_FALLBACK_MODELS = [
        'accounts/fireworks/models/deepseek-v4-flash-0731',
        'accounts/fireworks/models/deepseek-v4-flash-vision-exp',
        'accounts/fireworks/models/deepseek-v4-pro-0813',
        'accounts/fireworks/models/qwen3p8-max',
        'accounts/fireworks/models/qwen3p8-2p4t-a95b',
    ];

    /** Upstream's generator `OPENCODE_OPENAI_COMPLETIONS_LONG_CACHE_RETENTION_UNSUPPORTED_MODELS`, keyed `provider:id`. */
    private const array OPENCODE_OPENAI_COMPLETIONS_LONG_CACHE_RETENTION_UNSUPPORTED_MODELS = [
        'opencode:deepseek-v4-flash',
        'opencode:deepseek-v4.1-flash',
        'opencode:deepseek-v4-pro',
        'opencode:kimi-k2.5',
        'opencode:kimi-k2.6',
        'opencode:minimax-m2.7',
        'opencode-go:kimi-k2.6',
    ];

    /** Upstream's generator `QWEN_TOKEN_PLAN_PROVIDER_IDS`. */
    private const array QWEN_TOKEN_PLAN_PROVIDER_IDS = ['qwen-token-plan', 'qwen-token-plan-cn', 'qwen-token-plan-individual', 'qwen-token-plan-individual-cn'];

    /** Upstream's generator `OPENCODE_GO_GLM52_THINKING_LEVEL_MAP`. */
    private const array OPENCODE_GO_GLM52_THINKING_LEVEL_MAP = ['off' => null, 'minimal' => null, 'low' => null, 'medium' => null, 'high' => 'high', 'max' => 'max'];

    /**
     * Upstream's Ant Ling map (#11800): "Ling models think by default and only `thinking: { type:
     * "disabled" }` turns it off; `reasoning_effort` and `reasoning.effort` are ignored. models.dev
     * lists thinking as an on/off toggle, so expose only off and high."
     */
    private const array ANT_LING_THINKING_LEVEL_MAP = ['off' => 'off', 'minimal' => null, 'low' => null, 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => null];

    /**
     * Ant Ling's (`api.ant-ling.com`): models.dev's `bailing` entry, deprecated models left out
     * (upstream #11800, which retired the hand-written Ling and Ring 2.6 rows).
     *
     * @var array<string, array<int|string, mixed>>
     */
    private const array ANT_LING_MODELS = [
        // >>> generated from models.dev — rewritten by scripts/generate-models.php
        'Ling-3.0-flash' => ['Ling 3.0 Flash', 262_144, 32_768, true, false, 0.075, 0.224, 0.015, 0.0],
        'Ling-3.0-flash-VL' => ['Ling 3.0 Flash VL', 262_144, 32_768, true, true, 0.075, 0.224, 0.015, 0.0],
        'Ling-3.0-tiny' => ['Ling 3.0 Tiny', 131_072, 32_768, true, false, 0.0, 0.0, 0.0, 0.0],
        'Ling-3.1-flash' => ['Ling 3.1 Flash', 1_000_000, 32_768, true, false, 0.3, 0.9, 0.06, 0.0],
        'Ling-3.2-flash' => ['Ling 3.2 Flash', 1_000_000, 32_768, true, true, 0.0, 0.0, 0.0, 0.0],
        // <<< generated
    ];

    /**
     * Baseten's Model APIs: models.dev's `baseten` entry, deprecated models left out
     * (`processBasetenModels()`), the level map the generator builds — GLM-5.2's fixed one, an
     * explicit `off: "off"`/`high` toggle where models.dev lists a toggle, else the verified efforts.
     * "Baseten's GLM-5.2 endpoints are text-only despite models.dev reporting image input."
     *
     * @var array<string, array<int|string, mixed>>
     */
    private const array BASETEN_MODELS = [
        // >>> generated from models.dev — rewritten by scripts/generate-models.php
        'deepseek-ai/DeepSeek-V4-Pro-0813' => ['DeepSeek V4 Pro 0813', 1_048_576, 384_000, true, false, 1.32, 3.96, 0.132, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max'], 'supportsEffort' => true],
        'deepseek-ai/DeepSeek-V4.1-Flash-1017' => ['DeepSeek V4.1 Flash 1017', 1_048_576, 262_144, true, true, 0.3, 1.2, 0.007, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max'], 'supportsEffort' => true],
        'deepseek-ai/DeepSeek-V4.1-Flash-1017-Fast' => ['DeepSeek V4.1 Flash 1017 Fast', 1_048_576, 262_144, true, true, 0.6, 2.4, 0.014, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max'], 'supportsEffort' => true],
        'deepseek-ai/DeepSeek-V4.1-Flash-1214' => ['DeepSeek V4.1 Flash 1214', 1_048_576, 262_144, true, true, 0.25, 1.0, 0.005, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max'], 'supportsEffort' => true],
        'deepseek-ai/DeepSeek-V4.1-Flash-1214-Fast' => ['DeepSeek V4.1 Flash 1214 Fast', 1_048_576, 262_144, true, true, 0.5, 2.0, 0.01, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max'], 'supportsEffort' => true],
        'meta-models/muse-spark-open' => ['Muse Spark Open', 1_048_576, 131_072, true, true, 1.25, 4.25, 0.15, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null], 'supportsEffort' => true],
        'moonshotai/Kimi-K3' => ['Kimi K3', 1_048_576, 131_072, true, true, 3.0, 15.0, 0.3, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max'], 'supportsEffort' => true],
        'moonshotai/Kimi-K3.1-Pro' => ['Kimi K3.1 Pro', 1_048_576, 131_072, true, true, 2.0, 10.0, 0.2, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => 'max'], 'supportsEffort' => true],
        'nvidia/NVIDIA-Nemotron-3.5-Super-VL-120B-A12B' => ['Nemotron 3.5 Super VL', 1_048_576, 1_048_576, true, true, 0.2, 0.5, 0.04, 0.0, 'thinkingLevelMap' => ['off' => 'off', 'minimal' => null, 'low' => null, 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => null], 'supportsToggle' => true],
        'openai/gpt-oss-120b' => ['OpenAI GPT 120B', 131_072, 131_072, true, false, 0.1, 0.5, 0.1, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'supportsEffort' => true],
        'reflection/Beam-1.0' => ['Beam', 1_048_576, 131_072, true, false, 0.4, 1.2, 0.04, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'supportsEffort' => true],
        'zai-org/GLM-5.2' => ['GLM 5.2', 1_048_576, 131_072, true, false, 1.4, 4.4, 0.14, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => null, 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max'], 'supportsEffort' => true],
        'zai-org/GLM-5.3' => ['GLM 5.3', 1_048_576, 131_072, true, true, 1.4, 4.4, 0.14, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max'], 'supportsEffort' => true],
        'zai-org/GLM-5.3-Fast' => ['GLM 5.3 Fast', 1_048_576, 131_072, true, true, 2.1, 6.6, 0.21, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max'], 'supportsEffort' => true],
        'zai-org/GLM-5.3-Flash' => ['GLM 5.3 Flash', 1_048_576, 524_288, true, true, 0.15, 0.5, 0.03, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max'], 'supportsEffort' => true],
        'zai-org/GLM-5.4' => ['GLM 5.4', 1_048_576, 131_072, true, true, 1.4, 4.4, 0.18, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max'], 'supportsEffort' => true],
        // <<< generated
    ];

    /**
     * Upstream's gateway catalogue: models.dev's `cloudflare-ai-gateway` entry, `openai/…` on the
     * Responses passthrough, `anthropic/…` on the Messages one under the dashed id Anthropic accepts,
     * `workers-ai/…` on `/compat` — and the Workers AI catalogue mirrored there under that prefix,
     * "so the gateway keeps its OpenAI-compatible models stable". OpenAI's ids at OpenAI's list prices
     * ("Cloudflare AI Gateway passes OpenAI usage through at OpenAI list prices").
     *
     * @var array<string, array<int|string, mixed>>
     */
    private const array CLOUDFLARE_AI_GATEWAY_MODELS = [
        // >>> generated from models.dev — rewritten by scripts/generate-models.php
        'claude-fable-5' => ['Claude Fable 5', Api::AnthropicMessages, 1_000_000, 128_000, true, true, 10.0, 50.0, 1.0, 12.5, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'noThinkingToggle' => true],
        'claude-fable-5-1' => ['Claude Fable 5.1', Api::AnthropicMessages, 1_000_000, 128_000, true, true, 10.0, 50.0, 0.25, 12.5, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'noThinkingToggle' => true],
        'claude-fable-5-2' => ['Claude Fable 5.2', Api::AnthropicMessages, 1_000_000, 128_000, true, true, 8.0, 40.0, 0.2, 10.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'noThinkingToggle' => true],
        'claude-haiku-4-5' => ['Claude Haiku 4.5 (latest)', Api::AnthropicMessages, 200_000, 64_000, true, true, 1.0, 5.0, 0.1, 1.25],
        'claude-haiku-5-5' => ['Claude Haiku 5.5', Api::AnthropicMessages, 1_000_000, 128_000, true, true, 0.1, 0.5, 0.01, 0.125, 'tiers' => [[100_000, 0.5, 2.5, 0.05, 0.625]], 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'claude-opus-4-5' => ['Claude Opus 4.5 (latest)', Api::AnthropicMessages, 200_000, 64_000, true, true, 5.0, 25.0, 0.5, 6.25, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'claude-opus-4-6' => ['Claude Opus 4.6', Api::AnthropicMessages, 1_000_000, 128_000, true, true, 5.0, 25.0, 0.5, 6.25, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'claude-opus-4-7' => ['Claude Opus 4.7', Api::AnthropicMessages, 1_000_000, 128_000, true, true, 5.0, 25.0, 0.5, 6.25, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'claude-opus-4-8' => ['Claude Opus 4.8', Api::AnthropicMessages, 1_000_000, 128_000, true, true, 5.0, 25.0, 0.5, 6.25, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'claude-opus-5' => ['Claude Opus 5', Api::AnthropicMessages, 1_000_000, 128_000, true, true, 5.0, 25.0, 0.5, 6.25, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'claude-opus-5-5' => ['Claude Opus 5.5', Api::AnthropicMessages, 1_000_000, 128_000, true, true, 4.0, 20.0, 0.2, 5.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'noThinkingToggle' => true],
        'claude-opus-5-6' => ['Claude Opus 5.6', Api::AnthropicMessages, 1_000_000, 128_000, true, true, 4.0, 20.0, 0.2, 5.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'noThinkingToggle' => true],
        'claude-sonnet-4-6' => ['Claude Sonnet 4.6', Api::AnthropicMessages, 1_000_000, 128_000, true, true, 3.0, 15.0, 0.3, 3.75, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'claude-sonnet-5' => ['Claude Sonnet 5', Api::AnthropicMessages, 1_000_000, 128_000, true, true, 2.0, 10.0, 0.2, 2.5, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'claude-sonnet-5-5' => ['Claude Sonnet 5.5', Api::AnthropicMessages, 1_000_000, 128_000, true, true, 2.0, 10.0, 0.1, 2.5, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'noThinkingToggle' => true],
        'claude-sonnet-5-6' => ['Claude Sonnet 5.6', Api::AnthropicMessages, 1_000_000, 128_000, true, true, 2.0, 10.0, 0.1, 2.5, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'noThinkingToggle' => true],
        'gpt-4.1' => ['GPT-4.1', Api::OpenAiResponses, 1_047_576, 32_768, false, true, 2.0, 8.0, 0.5, 0.0],
        'gpt-4.1-mini' => ['GPT-4.1 mini', Api::OpenAiResponses, 1_047_576, 32_768, false, true, 0.4, 1.6, 0.1, 0.0],
        'gpt-4o' => ['GPT-4o', Api::OpenAiResponses, 128_000, 16_384, false, true, 1.25, 5.0, 0.0, 0.0],
        'gpt-4o-mini' => ['GPT-4o mini', Api::OpenAiResponses, 128_000, 16_384, false, true, 0.075, 0.3, 0.0, 0.0],
        'gpt-5.1' => ['GPT-5.1', Api::OpenAiResponses, 128_000, 128_000, true, true, 1.25, 10.0, 0.125, 0.0, 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'gpt-5.4' => ['GPT-5.4', Api::OpenAiResponses, 1_000_000, 128_000, true, true, 2.5, 15.0, 0.25, 2.5, 'tiers' => [[272_000, 5.0, 22.5, 0.5, 5.0]], 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'gpt-5.4-mini' => ['GPT-5.4 mini', Api::OpenAiResponses, 128_000, 128_000, true, true, 0.75, 4.5, 0.075, 0.0, 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'gpt-5.4-nano' => ['GPT-5.4 nano', Api::OpenAiResponses, 128_000, 128_000, true, true, 0.2, 1.25, 0.02, 0.0, 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'gpt-5.4-pro' => ['GPT-5.4 Pro', Api::OpenAiResponses, 1_000_000, 128_000, true, true, 30.0, 180.0, 30.0, 30.0, 'tiers' => [[272_000, 60.0, 270.0, 60.0, 60.0]], 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => null, 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'gpt-5.5' => ['GPT-5.5', Api::OpenAiResponses, 1_000_000, 128_000, true, true, 5.0, 30.0, 0.5, 5.0, 'tiers' => [[272_000, 10.0, 45.0, 1.0, 10.0]], 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'gpt-5.5-pro' => ['GPT-5.5 Pro', Api::OpenAiResponses, 1_000_000, 128_000, true, true, 30.0, 180.0, 30.0, 30.0, 'tiers' => [[272_000, 60.0, 270.0, 60.0, 60.0]], 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => null, 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'gpt-5.6-luna' => ['GPT-5.6 Luna', Api::OpenAiResponses, 1_050_000, 128_000, true, true, 0.2, 1.2, 0.02, 0.25, 'tiers' => [[272_000, 0.4, 1.8, 0.04, 0.5]], 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'gpt-5.6-sol' => ['GPT-5.6 Sol', Api::OpenAiResponses, 1_050_000, 128_000, true, true, 4.0, 20.0, 0.4, 5.0, 'tiers' => [[272_000, 8.0, 30.0, 0.8, 10.0]], 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'gpt-5.6-terra' => ['GPT-5.6 Terra', Api::OpenAiResponses, 1_050_000, 128_000, true, true, 2.0, 12.0, 0.2, 2.5, 'tiers' => [[272_000, 4.0, 18.0, 0.4, 5.0]], 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'gpt-6-astra' => ['GPT-6 Astra', Api::OpenAiResponses, 1_050_000, 128_000, true, true, 10.0, 50.0, 1.0, 12.5, 'tiers' => [[272_000, 20.0, 75.0, 2.0, 25.0]], 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'gpt-6-luna' => ['GPT-6 Luna', Api::OpenAiResponses, 1_050_000, 128_000, true, true, 0.1, 0.5, 0.01, 0.125, 'tiers' => [[272_000, 0.2, 0.75, 0.02, 0.25]], 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'gpt-6-sol' => ['GPT-6 Sol', Api::OpenAiResponses, 1_050_000, 128_000, true, true, 2.0, 10.0, 0.2, 2.5, 'tiers' => [[272_000, 4.0, 15.0, 0.4, 5.0]], 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'gpt-6.1-sol' => ['GPT-6.1 Sol', Api::OpenAiResponses, 1_050_000, 128_000, true, true, 2.0, 10.0, 0.1, 2.5, 'tiers' => [[272_000, 4.0, 15.0, 0.2, 5.0]], 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'gpt-6.1-terra' => ['GPT-6.1 Terra', Api::OpenAiResponses, 1_050_000, 128_000, true, true, 1.0, 5.0, 0.05, 1.25, 'tiers' => [[272_000, 2.0, 7.5, 0.1, 2.5]], 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'gpt-6.2-astra' => ['GPT-6.2 Astra', Api::OpenAiResponses, 1_050_000, 128_000, true, true, 8.0, 40.0, 0.4, 10.0, 'tiers' => [[272_000, 16.0, 60.0, 0.8, 20.0]], 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'gpt-6.2-sol' => ['GPT-6.2 Sol', Api::OpenAiResponses, 1_050_000, 128_000, true, true, 2.0, 10.0, 0.1, 2.5, 'tiers' => [[272_000, 4.0, 15.0, 0.2, 5.0]], 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'gpt-6.3-astra' => ['GPT-6.3 Astra', Api::OpenAiResponses, 1_050_000, 128_000, true, true, 8.0, 40.0, 0.4, 10.0, 'tiers' => [[272_000, 16.0, 60.0, 0.8, 20.0]], 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'workers-ai/@cf/daily-co/phonellm-mini-alpha-2' => ['PhoneLLM Mini Alpha 2', Api::OpenAiCompletions, 262_140, 262_140, false, false, 0.06, 0.24, 0.0, 0.0],
        'workers-ai/@cf/deepseek-ai/deepseek-v4.1-flash-1017' => ['DeepSeek V4.1 Flash 1017', Api::OpenAiCompletions, 1_048_576, 384_000, true, true, 0.3, 1.2, 0.006, 0.0, 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'workers-ai/@cf/deepseek-ai/deepseek-v4.1-flash-1214' => ['DeepSeek V4.1 Flash 1214', Api::OpenAiCompletions, 1_048_576, 384_000, true, true, 0.3, 1.2, 0.006, 0.0, 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'workers-ai/@cf/google/gemma-4-26b-a4b-it' => ['Gemma 4 26B A4B IT', Api::OpenAiCompletions, 256_000, 16_384, true, true, 0.1, 0.3, 0.05, 0.0],
        'workers-ai/@cf/ibm-granite/granite-4.0-h-micro' => ['Granite 4.0 H Micro', Api::OpenAiCompletions, 131_000, 131_000, false, false, 0.017, 0.112, 0.0, 0.0],
        'workers-ai/@cf/meta/llama-3.3-70b-instruct-fp8-fast' => ['Llama 3.3 70B Instruct fp8 Fast', Api::OpenAiCompletions, 24_000, 24_000, false, false, 0.293, 2.253, 0.0, 0.0],
        'workers-ai/@cf/meta/llama-4-scout-17b-16e-instruct' => ['Llama 4 Scout 17B 16E Instruct', Api::OpenAiCompletions, 131_000, 16_384, false, true, 0.27, 0.85, 0.0, 0.0],
        'workers-ai/@cf/mistralai/mistral-small-3.1-24b-instruct' => ['Mistral Small 3.1 24B Instruct', Api::OpenAiCompletions, 128_000, 128_000, false, true, 0.351, 0.555, 0.0, 0.0],
        'workers-ai/@cf/openai/gpt-oss-120b' => ['GPT OSS 120B', Api::OpenAiCompletions, 128_000, 16_384, true, false, 0.35, 0.75, 0.0, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'workers-ai/@cf/openai/gpt-oss-20b' => ['GPT OSS 20B', Api::OpenAiCompletions, 128_000, 16_384, true, false, 0.2, 0.3, 0.0, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'workers-ai/@cf/qwen/qwen3.8-27b' => ['Qwen3.8 27B', Api::OpenAiCompletions, 262_144, 262_144, true, true, 0.45, 3.2, 0.05, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => null, 'xhigh' => 'xhigh', 'max' => null]],
        'workers-ai/@cf/thinkingmachines/inkling-2-small' => ['Inkling 2 Small', Api::OpenAiCompletions, 1_048_576, 1_048_576, true, true, 0.3, 1.0, 0.1, 0.0, 'effortLevelMap' => ['off' => 'none', 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'workers-ai/@cf/zai-org/glm-4.7-flash' => ['GLM-4.7-Flash', Api::OpenAiCompletions, 131_072, 131_072, true, false, 0.0605, 0.4, 0.0, 0.0],
        'workers-ai/@cf/zai-org/glm-5.3' => ['Glm 5.3', Api::OpenAiCompletions, 1_048_576, 1_048_576, true, false, 1.4, 4.4, 0.26, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        // <<< generated
    ];

    /**
     * Upstream's Workers AI catalogue: models.dev's `cloudflare-workers-ai` entry on the
     * OpenAI-compatible `/ai/v1` endpoint.
     *
     * @var array<string, array<int|string, mixed>>
     */
    private const array CLOUDFLARE_WORKERS_AI_MODELS = [
        // >>> generated from models.dev — rewritten by scripts/generate-models.php
        '@cf/daily-co/phonellm-mini-alpha-2' => ['PhoneLLM Mini Alpha 2', 262_140, 262_140, false, false, 0.06, 0.24, 0.0, 0.0],
        '@cf/deepseek-ai/deepseek-v4.1-flash-1017' => ['DeepSeek V4.1 Flash 1017', 1_048_576, 384_000, true, true, 0.3, 1.2, 0.006, 0.0, 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        '@cf/deepseek-ai/deepseek-v4.1-flash-1214' => ['DeepSeek V4.1 Flash 1214', 1_048_576, 384_000, true, true, 0.3, 1.2, 0.006, 0.0, 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        '@cf/google/gemma-4-26b-a4b-it' => ['Gemma 4 26B A4B IT', 256_000, 16_384, true, true, 0.1, 0.3, 0.05, 0.0],
        '@cf/ibm-granite/granite-4.0-h-micro' => ['Granite 4.0 H Micro', 131_000, 131_000, false, false, 0.017, 0.112, 0.0, 0.0],
        '@cf/meta/llama-3.3-70b-instruct-fp8-fast' => ['Llama 3.3 70B Instruct fp8 Fast', 24_000, 24_000, false, false, 0.293, 2.253, 0.0, 0.0],
        '@cf/meta/llama-4-scout-17b-16e-instruct' => ['Llama 4 Scout 17B 16E Instruct', 131_000, 16_384, false, true, 0.27, 0.85, 0.0, 0.0],
        '@cf/mistralai/mistral-small-3.1-24b-instruct' => ['Mistral Small 3.1 24B Instruct', 128_000, 128_000, false, true, 0.351, 0.555, 0.0, 0.0],
        '@cf/openai/gpt-oss-120b' => ['GPT OSS 120B', 128_000, 16_384, true, false, 0.35, 0.75, 0.0, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        '@cf/openai/gpt-oss-20b' => ['GPT OSS 20B', 128_000, 16_384, true, false, 0.2, 0.3, 0.0, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        '@cf/qwen/qwen3.8-27b' => ['Qwen3.8 27B', 262_144, 262_144, true, true, 0.45, 3.2, 0.05, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => null, 'xhigh' => 'xhigh', 'max' => null]],
        '@cf/thinkingmachines/inkling-2-small' => ['Inkling 2 Small', 1_048_576, 1_048_576, true, true, 0.3, 1.0, 0.1, 0.0, 'effortLevelMap' => ['off' => 'none', 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        '@cf/zai-org/glm-4.7-flash' => ['GLM-4.7-Flash', 131_072, 131_072, true, false, 0.0605, 0.4, 0.0, 0.0],
        '@cf/zai-org/glm-5.3' => ['Glm 5.3', 1_048_576, 1_048_576, true, false, 1.4, 4.4, 0.26, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        // <<< generated
    ];

    /**
     * DeepSeek's own API: upstream's generator's two hand-written rows (`deepseekModels`). "DeepSeek
     * also offers time-based off-peak rates, which the cost schema cannot represent yet."
     *
     * @var array<string, array<int|string, mixed>>
     */
    private const array DEEPSEEK_MODELS = [
        // >>> generated from models.dev — rewritten by scripts/generate-models.php
        'deepseek-flash' => ['DeepSeek V4.1 Flash', 1_000_000, 384_000, true, true, 0.3, 1.2, 0.006, 0.0, 'thinkingLevelMap' => ['minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'max' => 'max']],
        'deepseek-v4-pro' => ['DeepSeek V4 Pro', 1_000_000, 384_000, true, false, 1.32, 3.96, 0.044, 0.0],
        // <<< generated
    ];

    /**
     * Fireworks (`processFireworksModels()`, models.dev's `fireworks-ai`): GLM and Kimi K3 models on
     * Chat Completions, everything else on its Anthropic-compatible Messages API.
     *
     * @var array<string, array<int|string, mixed>>
     */
    private const array FIREWORKS_MODELS = [
        // >>> generated from models.dev — rewritten by scripts/generate-models.php
        'accounts/fireworks/models/deepseek-v4p1-flash' => ['DeepSeek V4.1 Flash', Api::AnthropicMessages, 1_048_576, 384_000, true, true, 0.3, 1.2, 0.006, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max'], 'supportsToggle' => true, 'supportsEffort' => true],
        'accounts/fireworks/models/deepseek-v4p1-flash-1017' => ['DeepSeek V4.1 Flash 1017', Api::AnthropicMessages, 1_048_576, 384_000, true, true, 0.3, 1.2, 0.006, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max'], 'supportsToggle' => true, 'supportsEffort' => true],
        'accounts/fireworks/models/deepseek-v4p1-flash-1214' => ['DeepSeek V4.1 Flash 1214', Api::AnthropicMessages, 1_048_576, 384_000, true, true, 0.15, 0.6, 0.003, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max'], 'supportsToggle' => true, 'supportsEffort' => true],
        'accounts/fireworks/models/ember-1' => ['Ember-1', Api::AnthropicMessages, 1_048_576, 131_072, true, true, 3.0, 15.0, 0.3, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => 'max'], 'supportsToggle' => true, 'supportsEffort' => true],
        'accounts/fireworks/models/glm-5p3' => ['GLM 5.3', Api::OpenAiCompletions, 1_048_573, 262_144, true, false, 1.4, 4.4, 0.26, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max'], 'supportsEffort' => true],
        'accounts/fireworks/models/glm-5p3-flash' => ['GLM 5.3 Flash', Api::OpenAiCompletions, 1_048_573, 131_072, true, true, 0.15, 0.5, 0.03, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max'], 'supportsEffort' => true],
        'accounts/fireworks/models/glm-5p4' => ['GLM-5.4', Api::OpenAiCompletions, 1_048_573, 131_072, true, true, 1.4, 4.4, 0.26, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max'], 'supportsEffort' => true],
        'accounts/fireworks/models/hy4-flash' => ['Hy4 flash', Api::AnthropicMessages, 524_288, 65_536, true, true, 0.07, 0.281, 0.003, 0.0, 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => null, 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => null], 'supportsEffort' => true],
        'accounts/fireworks/models/hy4p1-flash' => ['Hy4.1 flash', Api::AnthropicMessages, 524_283, 65_536, true, true, 0.07, 0.281, 0.003, 0.0, 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => null, 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => null], 'supportsEffort' => true],
        'accounts/fireworks/models/inkling-2-mini' => ['Inkling 2 Mini', Api::AnthropicMessages, 1_048_576, 65_536, true, true, 0.15, 0.5, 0.015, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'supportsEffort' => true],
        'accounts/fireworks/models/inkling-2-small' => ['Inkling 2 Small', Api::AnthropicMessages, 1_048_576, 262_144, true, true, 0.3, 1.0, 0.03, 0.0, 'effortLevelMap' => ['off' => 'none', 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'supportsEffort' => true],
        'accounts/fireworks/models/kimi-k3' => ['Kimi K3', Api::OpenAiCompletions, 1_048_576, 1_048_576, true, true, 3.0, 15.0, 0.3, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => 'max'], 'supportsToggle' => true, 'supportsEffort' => true],
        'accounts/fireworks/models/kimi-k3p1-pro' => ['Kimi K3.1 Pro', Api::OpenAiCompletions, 1_048_576, 1_048_576, true, true, 2.0, 10.0, 0.2, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => 'max'], 'supportsToggle' => true, 'supportsEffort' => true],
        'accounts/fireworks/models/kimi-k3p2-flash' => ['Kimi K3.2 Flash', Api::OpenAiCompletions, 1_048_573, 1_048_573, true, true, 0.3, 1.2, 0.006, 0.0, 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max'], 'supportsEffort' => true],
        'accounts/fireworks/models/minimax-m3' => ['MiniMax-M3', Api::AnthropicMessages, 512_000, 512_000, true, true, 0.3, 1.2, 0.06, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null], 'supportsEffort' => true],
        'accounts/fireworks/models/minimax-m3p1-flash' => ['MiniMax-M3.1-Flash', Api::AnthropicMessages, 1_048_576, 524_288, true, true, 0.15, 0.6, 0.015, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'supportsEffort' => true],
        'accounts/fireworks/models/minimax-m4' => ['MiniMax-M4', Api::AnthropicMessages, 1_048_576, 262_144, true, true, 0.8, 3.1, 0.05, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'supportsEffort' => true],
        'accounts/fireworks/models/muse-spark-open' => ['Muse Spark Open', Api::AnthropicMessages, 1_048_576, 131_072, true, true, 1.25, 4.25, 0.15, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null], 'supportsEffort' => true],
        'accounts/fireworks/models/nemotron-3-ultra-nvfp4' => ['Nemotron 3 Ultra 550B A55B', Api::AnthropicMessages, 262_144, 128_000, true, false, 0.6, 2.4, 0.12, 0.0, 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => null, 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null], 'supportsEffort' => true],
        'accounts/fireworks/models/nemotron-3p5-super-vl' => ['Nemotron 3.5 Super VL 120B A12B', Api::AnthropicMessages, 1_048_573, 8_192, true, true, 0.2, 0.5, 0.04, 0.0, 'supportsToggle' => true],
        'accounts/fireworks/models/nemotron-lightning-3p5-30b-a3b' => ['Nemotron 3.5 Lightning 30B A3B', Api::AnthropicMessages, 262_144, 262_144, true, false, 0.05, 0.2, 0.01, 0.0, 'supportsToggle' => true],
        'accounts/fireworks/models/qwen3p8-2p4t-a95b' => ['Qwen3.8 2.4T A95B', Api::AnthropicMessages, 262_144, 131_072, true, false, 2.0, 6.0, 0.25, 0.0, 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => null, 'xhigh' => 'xhigh', 'max' => null], 'supportsEffort' => true],
        'accounts/fireworks/models/qwen3p8-max' => ['Qwen3.8 Max', Api::AnthropicMessages, 262_144, 131_072, true, true, 2.0, 6.0, 0.25, 0.0, 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => null, 'xhigh' => 'xhigh', 'max' => null], 'supportsEffort' => true],
        'accounts/fireworks/models/qwen4-max' => ['Qwen4 Max', Api::AnthropicMessages, 1_048_573, 262_144, true, true, 1.5, 4.5, 0.075, 0.0, 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null], 'supportsEffort' => true],
        'accounts/fireworks/models/ultramarine-1-flash' => ['Ultramarine 1 Flash', Api::AnthropicMessages, 1_048_576, 131_072, true, true, 0.15, 0.5, 0.03, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max'], 'supportsEffort' => true],
        'accounts/fireworks/models/ultramarine-1-flash-us' => ['Ultramarine 1 Flash (legacy -us ID)', Api::AnthropicMessages, 1_048_576, 131_072, true, true, 0.15, 0.5, 0.03, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max'], 'supportsEffort' => true],
        'accounts/fireworks/models/ultramarine-1p5-flash' => ['Ultramarine 1.5 Flash', Api::AnthropicMessages, 1_048_576, 1_048_576, true, true, 0.3, 1.0, 0.03, 0.0, 'effortLevelMap' => ['off' => 'none', 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'supportsEffort' => true],
        'accounts/fireworks/routers/deepseek-flash-latest' => ['DeepSeek Flash Latest', Api::AnthropicMessages, 1_048_576, 384_000, true, true, 0.3, 1.2, 0.006, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max'], 'supportsToggle' => true, 'supportsEffort' => true],
        'accounts/fireworks/routers/deepseek-v4p1-flash-1017-flex' => ['DeepSeek V4.1 Flash 1017 Flex', Api::AnthropicMessages, 1_048_576, 384_000, true, true, 0.15, 0.6, 0.003, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max'], 'supportsToggle' => true, 'supportsEffort' => true],
        'accounts/fireworks/routers/deepseek-v4p1-flash-1017-flex-spot' => ['DeepSeek V4.1 Flash 1017 Flex Spot', Api::AnthropicMessages, 1_048_576, 384_000, true, true, 0.075, 0.3, 0.0015, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max'], 'supportsToggle' => true, 'supportsEffort' => true],
        'accounts/fireworks/routers/deepseek-v4p1-flash-1017-spot' => ['DeepSeek V4.1 Flash 1017 Spot', Api::AnthropicMessages, 1_048_576, 384_000, true, true, 0.15, 0.6, 0.003, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max'], 'supportsToggle' => true, 'supportsEffort' => true],
        'accounts/fireworks/routers/deepseek-v4p1-flash-1017-ultrafast' => ['DeepSeek V4.1 Flash 1017 Ultra-fast', Api::AnthropicMessages, 1_048_576, 384_000, true, true, 1.2, 4.8, 0.024, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max'], 'supportsToggle' => true, 'supportsEffort' => true],
        'accounts/fireworks/routers/deepseek-v4p1-flash-1017-us' => ['DeepSeek V4.1 Flash 1017 (US)', Api::AnthropicMessages, 1_048_576, 384_000, true, true, 0.45, 1.8, 0.009, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max'], 'supportsToggle' => true, 'supportsEffort' => true],
        'accounts/fireworks/routers/deepseek-v4p1-flash-1017-us-spot' => ['DeepSeek V4.1 Flash 1017 Spot (US)', Api::AnthropicMessages, 1_048_576, 384_000, true, true, 0.225, 0.9, 0.0045, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max'], 'supportsToggle' => true, 'supportsEffort' => true],
        'accounts/fireworks/routers/deepseek-v4p1-flash-1214-flex' => ['DeepSeek V4.1 Flash 1214 Flex', Api::AnthropicMessages, 1_048_576, 384_000, true, true, 0.075, 0.6, 0.0, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max'], 'supportsToggle' => true, 'supportsEffort' => true],
        'accounts/fireworks/routers/deepseek-v4p1-flash-1214-flex-spot' => ['DeepSeek V4.1 Flash 1214 Flex Spot', Api::AnthropicMessages, 1_048_576, 384_000, true, true, 0.0375, 0.3, 0.0, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max'], 'supportsToggle' => true, 'supportsEffort' => true],
        'accounts/fireworks/routers/deepseek-v4p1-flash-1214-spot' => ['DeepSeek V4.1 Flash 1214 Spot', Api::AnthropicMessages, 1_048_576, 384_000, true, true, 0.075, 0.3, 0.0015, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max'], 'supportsToggle' => true, 'supportsEffort' => true],
        'accounts/fireworks/routers/deepseek-v4p1-flash-1214-ultrafast' => ['DeepSeek V4.1 Flash 1214 Ultra-fast', Api::AnthropicMessages, 1_048_576, 384_000, true, true, 0.375, 1.5, 0.0075, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max'], 'supportsToggle' => true, 'supportsEffort' => true],
        'accounts/fireworks/routers/deepseek-v4p1-flash-1214-us' => ['DeepSeek V4.1 Flash 1214 (US)', Api::AnthropicMessages, 1_048_576, 384_000, true, true, 0.1875, 0.75, 0.00375, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max'], 'supportsToggle' => true, 'supportsEffort' => true],
        'accounts/fireworks/routers/deepseek-v4p1-flash-1214-us-spot' => ['DeepSeek V4.1 Flash 1214 Spot (US)', Api::AnthropicMessages, 1_048_576, 384_000, true, true, 0.09375, 0.375, 0.001875, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max'], 'supportsToggle' => true, 'supportsEffort' => true],
        'accounts/fireworks/routers/deepseek-v4p1-flash-spot' => ['DeepSeek V4.1 Flash Spot', Api::AnthropicMessages, 1_048_576, 384_000, true, true, 0.15, 0.6, 0.003, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max'], 'supportsToggle' => true, 'supportsEffort' => true],
        'accounts/fireworks/routers/deepseek-v4p1-flash-us' => ['DeepSeek V4.1 Flash (US)', Api::AnthropicMessages, 1_048_576, 384_000, true, true, 0.45, 1.8, 0.009, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max'], 'supportsToggle' => true, 'supportsEffort' => true],
        'accounts/fireworks/routers/deepseek-v4p1-flash-us-spot' => ['DeepSeek V4.1 Flash Spot (US)', Api::AnthropicMessages, 1_048_576, 384_000, true, true, 0.225, 0.9, 0.0045, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max'], 'supportsToggle' => true, 'supportsEffort' => true],
        'accounts/fireworks/routers/ember-1-spot' => ['Ember-1 Spot', Api::AnthropicMessages, 1_048_576, 131_072, true, true, 1.5, 7.5, 0.15, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => 'max'], 'supportsToggle' => true, 'supportsEffort' => true],
        'accounts/fireworks/routers/glm-5p3-fast' => ['GLM 5.3 Fast', Api::OpenAiCompletions, 1_048_572, 262_144, true, false, 2.1, 6.6, 0.39, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max'], 'supportsEffort' => true],
        'accounts/fireworks/routers/glm-5p3-flash-flex' => ['GLM 5.3 Flash Flex', Api::OpenAiCompletions, 1_048_573, 131_072, true, true, 0.075, 0.25, 0.015, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max'], 'supportsEffort' => true],
        'accounts/fireworks/routers/glm-5p3-flash-flex-spot' => ['GLM 5.3 Flash Flex Spot', Api::OpenAiCompletions, 1_048_573, 131_072, true, true, 0.0375, 0.125, 0.0075, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max'], 'supportsEffort' => true],
        'accounts/fireworks/routers/glm-5p3-flash-spot' => ['GLM 5.3 Flash Spot', Api::OpenAiCompletions, 1_048_573, 131_072, true, true, 0.075, 0.25, 0.015, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max'], 'supportsEffort' => true],
        'accounts/fireworks/routers/glm-5p3-flash-ultrafast' => ['GLM 5.3 Flash Ultra-fast', Api::OpenAiCompletions, 1_048_576, 131_072, true, true, 0.375, 1.25, 0.075, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max'], 'supportsEffort' => true],
        'accounts/fireworks/routers/glm-5p3-flash-us' => ['GLM 5.3 Flash (US)', Api::OpenAiCompletions, 1_048_573, 131_072, true, true, 0.225, 0.75, 0.045, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max'], 'supportsEffort' => true],
        'accounts/fireworks/routers/glm-5p3-flash-us-spot' => ['GLM 5.3 Flash Spot (US)', Api::OpenAiCompletions, 1_048_573, 131_072, true, true, 0.1125, 0.375, 0.0225, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max'], 'supportsEffort' => true],
        'accounts/fireworks/routers/glm-5p3-flex' => ['GLM 5.3 Flex', Api::OpenAiCompletions, 1_048_573, 262_144, true, false, 0.7, 2.2, 0.13, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max'], 'supportsEffort' => true],
        'accounts/fireworks/routers/glm-5p3-flex-spot' => ['GLM 5.3 Flex Spot', Api::OpenAiCompletions, 1_048_573, 262_144, true, false, 0.35, 1.1, 0.065, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max'], 'supportsEffort' => true],
        'accounts/fireworks/routers/glm-5p3-spot' => ['GLM 5.3 Spot', Api::OpenAiCompletions, 1_048_573, 262_144, true, false, 0.7, 2.2, 0.13, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max'], 'supportsEffort' => true],
        'accounts/fireworks/routers/glm-5p3-us' => ['GLM 5.3 (US)', Api::OpenAiCompletions, 1_048_573, 262_144, true, false, 2.1, 6.6, 0.39, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max'], 'supportsEffort' => true],
        'accounts/fireworks/routers/glm-5p3-us-spot' => ['GLM 5.3 Spot (US)', Api::OpenAiCompletions, 1_048_573, 262_144, true, false, 1.05, 3.3, 0.195, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max'], 'supportsEffort' => true],
        'accounts/fireworks/routers/glm-5p4-spot' => ['GLM-5.4 Spot', Api::OpenAiCompletions, 1_048_573, 131_072, true, true, 0.7, 2.2, 0.13, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max'], 'supportsEffort' => true],
        'accounts/fireworks/routers/glm-fast-latest' => ['GLM 5.3 Fast (Latest)', Api::OpenAiCompletions, 1_048_572, 262_144, true, false, 2.1, 6.6, 0.39, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max'], 'supportsEffort' => true],
        'accounts/fireworks/routers/glm-flash-latest' => ['GLM Flash Latest (GLM 5.3 Flash)', Api::OpenAiCompletions, 1_048_573, 131_072, true, true, 0.15, 0.5, 0.03, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max'], 'supportsEffort' => true],
        'accounts/fireworks/routers/glm-latest' => ['GLM Latest', Api::OpenAiCompletions, 1_048_573, 262_144, true, false, 1.4, 4.4, 0.26, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max'], 'supportsEffort' => true],
        'accounts/fireworks/routers/hy4-flash-spot' => ['Hy4 flash Spot', Api::AnthropicMessages, 524_288, 65_536, true, true, 0.035, 0.1405, 0.0015, 0.0, 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => null, 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => null], 'supportsEffort' => true],
        'accounts/fireworks/routers/inkling-2-mini-spot' => ['Inkling 2 Mini Spot', Api::AnthropicMessages, 1_048_576, 65_536, true, true, 0.075, 0.25, 0.0075, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'supportsEffort' => true],
        'accounts/fireworks/routers/kimi-fast-latest' => ['Kimi Fast Latest', Api::AnthropicMessages, 1_048_576, 1_048_576, true, true, 4.5, 22.5, 0.45, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => 'max'], 'supportsToggle' => true, 'supportsEffort' => true],
        'accounts/fireworks/routers/kimi-k3-fast' => ['Kimi K3 Fast', Api::OpenAiCompletions, 1_048_576, 1_048_576, true, true, 4.5, 22.5, 0.45, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => 'max'], 'supportsToggle' => true, 'supportsEffort' => true],
        'accounts/fireworks/routers/kimi-k3-spot' => ['Kimi K3 Spot', Api::OpenAiCompletions, 1_048_576, 1_048_576, true, true, 1.5, 7.5, 0.15, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => 'max'], 'supportsToggle' => true, 'supportsEffort' => true],
        'accounts/fireworks/routers/kimi-k3-us' => ['Kimi K3 (US)', Api::OpenAiCompletions, 1_048_576, 1_048_576, true, true, 4.5, 22.5, 0.45, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => 'max'], 'supportsToggle' => true, 'supportsEffort' => true],
        'accounts/fireworks/routers/kimi-k3-us-spot' => ['Kimi K3 Spot (US)', Api::OpenAiCompletions, 1_048_576, 1_048_576, true, true, 2.25, 11.25, 0.225, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => 'max'], 'supportsToggle' => true, 'supportsEffort' => true],
        'accounts/fireworks/routers/kimi-k3p1-pro-flex' => ['Kimi K3.1 Pro Flex', Api::OpenAiCompletions, 1_048_576, 1_048_576, true, true, 1.0, 5.0, 0.1, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => 'max'], 'supportsToggle' => true, 'supportsEffort' => true],
        'accounts/fireworks/routers/kimi-k3p1-pro-spot' => ['Kimi K3.1 Pro Spot', Api::OpenAiCompletions, 1_048_576, 1_048_576, true, true, 1.0, 5.0, 0.1, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => 'max'], 'supportsToggle' => true, 'supportsEffort' => true],
        'accounts/fireworks/routers/kimi-k3p1-pro-ultrafast' => ['Kimi K3.1 Pro Ultra-fast', Api::OpenAiCompletions, 1_048_576, 1_048_576, true, true, 5.0, 25.0, 0.5, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => 'max'], 'supportsToggle' => true, 'supportsEffort' => true],
        'accounts/fireworks/routers/kimi-k3p1-pro-us' => ['Kimi K3.1 Pro (US)', Api::OpenAiCompletions, 1_048_576, 1_048_576, true, true, 2.5, 12.5, 0.25, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => 'max'], 'supportsToggle' => true, 'supportsEffort' => true],
        'accounts/fireworks/routers/kimi-k3p1-pro-us-spot' => ['Kimi K3.1 Pro Spot (US)', Api::OpenAiCompletions, 1_048_576, 1_048_576, true, true, 1.25, 6.25, 0.125, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => 'max'], 'supportsToggle' => true, 'supportsEffort' => true],
        'accounts/fireworks/routers/kimi-k3p2-flash-flex' => ['Kimi K3.2 Flash Flex', Api::OpenAiCompletions, 1_048_573, 1_048_573, true, true, 0.15, 0.6, 0.0, 0.0, 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max'], 'supportsEffort' => true],
        'accounts/fireworks/routers/kimi-k3p2-flash-spot' => ['Kimi K3.2 Flash Spot', Api::OpenAiCompletions, 1_048_573, 1_048_573, true, true, 0.15, 0.6, 0.003, 0.0, 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max'], 'supportsEffort' => true],
        'accounts/fireworks/routers/kimi-k3p2-flash-us' => ['Kimi K3.2 Flash (US)', Api::OpenAiCompletions, 1_048_573, 1_048_573, true, true, 0.375, 1.5, 0.0075, 0.0, 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max'], 'supportsEffort' => true],
        'accounts/fireworks/routers/kimi-latest' => ['Kimi Latest (Kimi K3.1 Pro)', Api::AnthropicMessages, 1_048_576, 1_048_576, true, true, 2.0, 10.0, 0.2, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => 'max'], 'supportsToggle' => true, 'supportsEffort' => true],
        'accounts/fireworks/routers/minimax-latest' => ['MiniMax Latest', Api::AnthropicMessages, 512_000, 512_000, true, true, 0.3, 1.2, 0.06, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null], 'supportsEffort' => true],
        'accounts/fireworks/routers/minimax-m3p1-flash-spot' => ['MiniMax-M3.1-Flash Spot', Api::AnthropicMessages, 1_048_576, 524_288, true, true, 0.075, 0.3, 0.0075, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'supportsEffort' => true],
        'accounts/fireworks/routers/muse-spark-open-spot' => ['Muse Spark Open Spot', Api::AnthropicMessages, 1_048_576, 131_072, true, true, 0.625, 2.125, 0.075, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null], 'supportsEffort' => true],
        'accounts/fireworks/routers/muse-spark-open-ultrafast' => ['Muse Spark Open Ultra-fast', Api::AnthropicMessages, 1_048_576, 131_072, true, true, 3.125, 10.625, 0.375, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null], 'supportsEffort' => true],
        'accounts/fireworks/routers/nemotron-3-ultra-nvfp4-spot' => ['Nemotron 3 Ultra 550B A55B Spot', Api::AnthropicMessages, 262_144, 128_000, true, false, 0.3, 1.2, 0.06, 0.0, 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => null, 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null], 'supportsEffort' => true],
        'accounts/fireworks/routers/nemotron-lightning-3p5-30b-a3b-spot' => ['Nemotron 3.5 Lightning 30B A3B Spot', Api::AnthropicMessages, 262_144, 262_144, true, false, 0.025, 0.1, 0.005, 0.0, 'supportsToggle' => true],
        'accounts/fireworks/routers/qwen-max-latest' => ['Qwen Max Latest (Qwen3.8 Max)', Api::AnthropicMessages, 262_144, 131_072, true, true, 2.0, 6.0, 0.25, 0.0, 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => null, 'xhigh' => 'xhigh', 'max' => null], 'supportsEffort' => true],
        'accounts/fireworks/routers/qwen4-max-spot' => ['Qwen4 Max Spot', Api::AnthropicMessages, 1_048_573, 262_144, true, true, 0.75, 2.25, 0.0375, 0.0, 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null], 'supportsEffort' => true],
        // <<< generated
    ];

    /**
     * Hugging Face's router: models.dev's `huggingface` entry.
     *
     * @var array<string, array<int|string, mixed>>
     */
    private const array HUGGINGFACE_MODELS = [
        // >>> generated from models.dev — rewritten by scripts/generate-models.php
        'Amazon-FMR/Ergo' => ['Ergo 1.0', 1_048_576, 131_072, true, false, 0.9, 2.1, 0.03, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'CohereLabs/c4ai-command-a-03-2025' => ['Command A', 256_000, 8_192, false, false, 2.5, 10.0, 0.0, 0.0],
        'CohereLabs/c4ai-command-r-08-2024' => ['Command R', 128_000, 4_000, false, false, 0.15, 0.6, 0.0, 0.0],
        'CohereLabs/c4ai-command-r-plus-08-2024' => ['Command R+', 128_000, 4_000, false, false, 2.5, 10.0, 0.0, 0.0],
        'CohereLabs/c4ai-command-r7b-12-2024' => ['Command R7B', 128_000, 4_000, false, false, 0.0375, 0.15, 0.0, 0.0],
        'CohereLabs/command-a-plus-05-2026-bf16' => ['Command A Plus', 192_000, 64_000, true, true, 0.3, 1.5, 0.15, 0.0],
        'LiquidAI/LFM2.5-24B-A2B' => ['LFM2.5-24B-A2B', 128_000, 8_192, true, false, 0.05, 0.7, 0.025, 0.0],
        'LiquidAI/LFM3-1.7B' => ['LFM3-1.7B', 262_144, 8_192, true, false, 0.08, 0.2, 0.02, 0.0],
        'MiniMaxAI/MiniMax-M2.5' => ['MiniMax-M2.5', 65_536, 65_536, true, false, 0.3, 1.2, 0.06, 0.0],
        'MiniMaxAI/MiniMax-M2.7' => ['MiniMax-M2.7', 196_608, 131_072, true, false, 0.6, 1.8, 0.0, 0.0],
        'MiniMaxAI/MiniMax-M3' => ['MiniMax-M3', 1_048_576, 524_288, true, true, 0.23, 0.96, 0.05, 0.0],
        'MiniMaxAI/MiniMax-M3.1-Flash' => ['MiniMax-M3.1-Flash', 1_048_576, 524_288, true, true, 0.09, 0.38, 0.009, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'Motif-Technologies/Motif-3' => ['Motif 3', 262_144, 262_144, true, false, 0.3, 1.2, 0.06, 0.0],
        'PrimeIntellect/INTELLECT-4' => ['INTELLECT-4', 1_048_576, 131_072, true, false, 0.1, 0.4, 0.01, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'Qwen/Qwen2.5-72B-Instruct' => ['Qwen2.5 72B Instruct', 32_768, 8_192, false, false, 0.36, 0.4, 0.0, 0.0],
        'Qwen/Qwen3-14B' => ['Qwen3 14B', 40_960, 32_768, true, false, 0.12, 0.24, 0.0, 0.0],
        'Qwen/Qwen3-235B-A22B-Instruct-2507' => ['Qwen3 235B-A22B Instruct 2507', 262_144, 16_384, false, false, 0.09, 0.55, 0.0, 0.0],
        'Qwen/Qwen3-30B-A3B' => ['Qwen3 30B A3B', 40_960, 16_384, true, false, 0.12, 0.5, 0.0, 0.0],
        'Qwen/Qwen3-32B' => ['Qwen3 32B', 40_960, 16_384, true, false, 0.08, 0.28, 0.0, 0.0],
        'Qwen/Qwen3-Coder-30B-A3B-Instruct' => ['Qwen3-Coder 30B-A3B Instruct', 262_144, 65_536, false, false, 0.15, 0.6, 0.0, 0.0],
        'Qwen/Qwen3-Coder-480B-A35B-Instruct' => ['Qwen3-Coder 480B-A35B Instruct', 262_144, 65_536, false, false, 0.3, 1.0, 0.1, 0.0],
        'Qwen/Qwen3-Coder-Next' => ['Qwen3-Coder-Next', 262_144, 65_536, false, false, 0.12, 0.8, 0.07, 0.0],
        'Qwen/Qwen3-Next-80B-A3B-Instruct' => ['Qwen3-Next-80B-A3B-Instruct', 262_144, 32_768, false, false, 0.09, 1.1, 0.0, 0.0],
        'Qwen/Qwen3-VL-235B-A22B-Instruct' => ['Qwen3 VL 235B A22B Instruct', 262_144, 32_768, false, true, 0.2, 0.88, 0.11, 0.0],
        'Qwen/Qwen3-VL-30B-A3B-Instruct' => ['Qwen3 VL 30B A3B Instruct', 262_144, 32_768, false, true, 0.15, 0.6, 0.0, 0.0],
        'Qwen/Qwen3-VL-8B-Instruct' => ['Qwen3 VL 8B Instruct', 262_144, 32_768, false, true, 0.25, 0.75, 0.12, 0.0],
        'Qwen/Qwen3.5-27B' => ['Qwen3.5 27B', 262_144, 65_536, true, true, 0.26, 2.6, 0.0, 0.0],
        'Qwen/Qwen3.5-35B-A3B' => ['Qwen3.5 35B-A3B', 262_144, 65_536, true, true, 0.14, 1.0, 0.05, 0.0],
        'Qwen/Qwen3.5-397B-A17B' => ['Qwen3.5-397B-A17B', 262_144, 65_536, true, true, 0.45, 3.0, 0.22, 0.0, 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'Qwen/Qwen3.5-9B' => ['Qwen3.5 9B', 262_144, 65_536, true, true, 0.085, 0.125, 0.0765, 0.0],
        'Qwen/Qwen3.6-27B' => ['Qwen3.6 27B', 262_144, 65_536, true, true, 0.32, 3.2, 0.0, 0.0],
        'Qwen/Qwen3.6-35B-A3B' => ['Qwen3.6 35B-A3B', 262_144, 65_536, true, true, 0.1, 0.89, 0.035, 0.0],
        'Qwen/Qwen3.8-2.4T-A95B' => ['Qwen3.8 2.4T A95B', 1_000_000, 131_072, true, false, 2.0, 6.0, 0.25, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => null, 'xhigh' => 'xhigh', 'max' => null]],
        'Qwen/Qwen3.8-27B' => ['Qwen3.8 27B', 262_144, 131_072, true, true, 0.14, 1.1, 0.042, 0.0, 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => null, 'xhigh' => 'xhigh', 'max' => null]],
        'Qwen/Qwen4-35B-A3B' => ['Qwen4 35B-A3B', 1_048_576, 262_144, true, true, 0.06, 0.1, 0.0015, 0.0, 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'RadixArk/DaisyRose-27B' => ['DaisyRose-27B', 262_144, 262_144, true, true, 0.2, 2.5, 0.05, 0.0, 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => null, 'xhigh' => 'xhigh', 'max' => null]],
        'RekaAI/reka-edge-2603' => ['Reka Edge', 16_384, 14_745, false, true, 0.1, 0.1, 0.0, 0.0],
        'XiaomiMiMo/MiMo-V2.6-Flash-MOPD' => ['MiMo-V2.6-Flash-MOPD', 1_048_576, 32_768, true, false, 0.5, 1.0, 0.05, 0.0, 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'XiaomiMiMo/MiMo-V2.6-Flash-RL' => ['MiMo-V2.6-Flash', 1_048_576, 131_072, true, true, 0.07, 0.14, 0.0014, 0.0, 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'XiaomiMiMo/MiMo-V2.6-Pro-RL' => ['MiMo-V2.6-Pro', 1_048_576, 131_072, true, true, 0.3655, 0.7395, 0.00306, 0.0, 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'deepseek-ai/DeepSeek-V3' => ['DeepSeek-V3', 163_840, 8_192, false, false, 0.32, 0.89, 0.0, 0.0],
        'deepseek-ai/DeepSeek-V3.1' => ['DeepSeek-V3.1', 163_840, 8_192, true, false, 0.25, 0.95, 0.13, 0.0],
        'deepseek-ai/DeepSeek-V3.2' => ['DeepSeek-V3.2', 163_840, 32_768, true, false, 0.26, 0.38, 0.13, 0.0],
        'deepseek-ai/DeepSeek-V4-Flash' => ['DeepSeek V4 Flash', 1_048_576, 384_000, true, false, 0.07, 0.14, 0.014, 0.0, 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => null, 'medium' => null, 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'deepseek-ai/DeepSeek-V4-Flash-0731' => ['DeepSeek V4 Flash 0731', 1_048_576, 384_000, true, false, 0.06, 0.18, 0.015, 0.0, 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'deepseek-ai/DeepSeek-V4-Flash-Vision-Exp' => ['DeepSeek V4 Flash Vision Exp', 1_048_576, 262_144, true, true, 0.2156, 0.6468, 0.0069, 0.0, 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'deepseek-ai/DeepSeek-V4-Pro' => ['DeepSeek V4 Pro', 1_048_576, 393_216, true, false, 1.3, 2.6, 0.1, 0.0, 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => null, 'medium' => null, 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'deepseek-ai/DeepSeek-V4-Pro-0813' => ['DeepSeek V4 Pro 0813', 1_048_576, 384_000, true, false, 0.9, 2.6, 0.0873, 0.0, 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'deepseek-ai/DeepSeek-V4.1-Flash' => ['DeepSeek V4.1 Flash', 1_048_576, 384_000, true, true, 0.05, 0.24, 0.024, 0.0, 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'deepseek-ai/DeepSeek-V4.1-Flash-1017' => ['DeepSeek V4.1 Flash 1017', 1_048_576, 384_000, true, true, 0.045, 0.27, 0.0025, 0.0, 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'deepseek-ai/DeepSeek-V4.1-Flash-1214' => ['DeepSeek V4.1 Flash 1214', 1_048_576, 384_000, true, true, 0.07, 0.12, 0.0091, 0.0, 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'google/gemma-3-12b-it' => ['Gemma 3 12B IT', 131_072, 131_072, false, true, 0.05, 0.15, 0.0, 0.0],
        'google/gemma-3-27b-it' => ['Gemma 3 27B IT', 131_072, 131_072, false, true, 0.08, 0.16, 0.0, 0.0],
        'google/gemma-4-26B-A4B-it' => ['Gemma 4 26B A4B IT', 262_144, 32_768, true, true, 0.039, 0.141, 0.02, 0.0],
        'google/gemma-4-31B-it' => ['Gemma 4 31B IT', 262_144, 32_768, true, true, 0.059, 0.098, 0.029, 0.0],
        'ibm-granite/granite-4.2-8b' => ['Granite 4.2 8B', 131_072, 117_964, true, false, 0.06, 0.15, 0.015, 0.0, 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'inclusionAI/LingSante-3.1-air-VL' => ['LingSante 3.1 Air VL', 131_072, 32_768, true, true, 0.12, 0.36, 0.024, 0.0],
        'meta-llama/Llama-3.1-70B-Instruct' => ['Llama-3.1-70B-Instruct', 131_072, 4_096, false, false, 0.72, 0.72, 0.0, 0.0],
        'meta-llama/Llama-3.1-8B-Instruct' => ['Llama-3.1-8B-Instruct', 131_072, 4_096, false, false, 0.02, 0.04, 0.0, 0.0],
        'meta-llama/Llama-3.3-70B-Instruct' => ['Llama-3.3-70B-Instruct', 131_072, 128_000, false, false, 0.1, 0.32, 0.0, 0.0],
        'meta-llama/Llama-4-Maverick-17B-128E-Instruct' => ['Llama 4 Maverick 17B Instruct', 524_288, 16_384, false, true, 0.35, 1.0, 0.17, 0.0],
        'meta-models/Muse-Glimmer-1.5-30B' => ['Muse Glimmer 1.5', 1_048_576, 1_048_576, true, true, 0.26, 1.08, 0.035, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'meta-models/Muse-Glimmer-30B' => ['Muse Glimmer 30B', 131_072, 131_072, true, true, 0.3, 1.2, 0.04, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'meta-models/Muse-Spark-Open-816B-A42B' => ['Muse Spark Open', 1_048_576, 131_072, true, true, 1.25, 4.25, 0.15, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'mistralai/Mistral-Large-4-1T-A52B' => ['Mistral Large 4', 1_048_576, 262_144, true, true, 0.7, 2.1, 0.07, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'mistralai/NemoChonk-Flash-422B-A24B-Preview' => ['Mistral 5 Flash', 1_048_576, 262_144, true, true, 0.21, 0.6, 0.025, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'mistralai/NemoChonk-Nano-95B-A7B-Preview' => ['Mistral 5 Nano', 1_048_576, 262_144, true, true, 0.105, 0.3, 0.0125, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'moonshotai/Kimi-K2.5' => ['Kimi-K2.5', 262_144, 262_144, true, true, 0.6, 3.0, 0.1, 0.0],
        'moonshotai/Kimi-K2.6' => ['Kimi-K2.6', 262_144, 262_144, true, true, 0.57, 2.4, 0.114, 0.0],
        'moonshotai/Kimi-K2.7-Code' => ['Kimi K2.7 Code', 262_144, 262_144, true, true, 0.6, 3.0, 0.12, 0.0],
        'moonshotai/Kimi-K3' => ['Kimi K3', 1_048_576, 1_048_576, true, true, 0.517, 10.656, 0.243, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'moonshotai/Kimi-K3.1-Pro' => ['Kimi K3.1 Pro', 1_048_576, 1_048_576, true, true, 1.0, 5.0, 0.1, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'nvidia/NVIDIA-Nemotron-3-Super-120B-A12B-FP8' => ['Nemotron 3 Super 120B A12B', 262_144, 262_144, true, false, 0.075, 0.4, 0.0, 0.0, 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => null, 'xhigh' => null, 'max' => null]],
        'nvidia/NVIDIA-Nemotron-3-Ultra-550B-A55B-BF16' => ['Nemotron 3 Ultra 550B A55B', 262_144, 128_000, true, false, 0.3, 1.2, 0.06, 0.0, 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => null, 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'nvidia/NVIDIA-Nemotron-3.5-Lightning-30B-A3B-BF16' => ['Nemotron 3.5 Lightning 30B A3B', 262_144, 262_144, true, false, 0.025, 0.1, 0.005, 0.0],
        'nvidia/NVIDIA-Nemotron-3.5-Super-VL-120B-A12B-BF16' => ['Nemotron 3.5 Super VL 120B A12B', 1_048_576, 8_192, true, true, 0.1, 0.4, 0.08, 0.0],
        'openai/gpt-oss-120b' => ['GPT OSS 120B', 131_072, 131_072, true, false, 0.03, 0.15, 0.015, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'openai/gpt-oss-20b' => ['GPT OSS 20B', 131_072, 131_072, true, false, 0.03, 0.13, 0.03, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'openai/gpt-oss-safeguard-20b' => ['GPT OSS Safeguard 20B', 131_072, 131_072, true, false, 0.07, 0.2, 0.0, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'reflection/Beam-1.0-501B-A23B' => ['Beam 1.0 501B A23B', 1_048_576, 131_072, true, false, 0.125, 0.4, 0.015, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'tencent/Hy4' => ['Hy4', 1_048_576, 65_536, true, true, 0.417, 1.2505, 0.021, 0.0, 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => null, 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'tencent/Hy4-flash' => ['Hy4 flash', 1_048_576, 65_536, true, true, 0.035, 0.1405, 0.0015, 0.0, 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => null, 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'tencent/Hy4.1-flash' => ['Hy4.1 flash', 1_048_576, 65_536, true, true, 0.055, 0.165, 0.00165, 0.0, 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => null, 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'thinkingmachines/Inkling' => ['Inkling', 1_048_576, 262_144, true, true, 1.2, 5.0, 0.27, 0.0, 'effortLevelMap' => ['off' => 'none', 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'thinkingmachines/Inkling-2-Mini' => ['Inkling 2 Mini', 1_048_576, 65_536, true, true, 0.06, 0.24, 0.012, 0.0, 'effortLevelMap' => ['off' => 'none', 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'thinkingmachines/Inkling-2-Small' => ['Inkling 2 Small', 1_048_576, 262_144, true, true, 0.3, 1.0, 0.03, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'zai-org/GLM-4.6' => ['GLM-4.6', 202_752, 131_072, true, false, 0.5, 2.0, 0.1, 0.0],
        'zai-org/GLM-4.7' => ['GLM-4.7', 202_752, 131_072, true, false, 0.4, 1.75, 0.08, 0.0],
        'zai-org/GLM-4.7-Flash' => ['GLM-4.7-Flash', 131_072, 128_000, true, false, 0.0605, 0.4, 0.0, 0.0],
        'zai-org/GLM-5' => ['GLM-5', 202_752, 131_072, true, false, 1.0, 3.2, 0.0, 0.0],
        'zai-org/GLM-5.2' => ['GLM-5.2', 1_048_576, 131_072, true, false, 0.5625, 1.8, 0.105, 0.0, 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => null, 'medium' => null, 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'zai-org/GLM-5.3' => ['GLM-5.3', 1_048_576, 131_072, true, false, 0.0774, 1.554, 0.0765, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'zai-org/GLM-5.3-Flash' => ['GLM-5.3-Flash', 1_048_576, 131_072, true, true, 0.042, 0.184, 0.041, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'zai-org/GLM-5.4' => ['GLM-5.4', 1_048_576, 131_072, true, false, 1.12, 0.9, 0.18, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        // <<< generated
    ];

    /**
     * Upstream's `catalog/providers/google-ai-ultra.ts`, by hand as upstream's is: "Google AI Ultra
     * plan models, served by the Interactions API on the user's plan quota. The plan has no model
     * list endpoint, so the partner docs require this fixed list. Usage is covered by the plan: no
     * cost. Thinking levels per the partner docs: Neon and Hydrogen low..xhigh, Carbon low..high,
     * Flash-Lite minimal..high."
     *
     * @var array<string, array<int|string, mixed>>
     */
    private const array GOOGLE_AI_ULTRA_MODELS = [
        'gemini-3.5-flash-lite' => ['Gemini 3.5 Flash-Lite', 1_048_576, 65_536, true, true, 0.0, 0.0, 0.0, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'gemini-4-carbon' => ['Gemini 4 Carbon', 1_048_576, 65_536, true, true, 0.0, 0.0, 0.0, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'gemini-4-hydrogen' => ['Gemini 4 Hydrogen', 1_048_576, 65_536, true, true, 0.0, 0.0, 0.0, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'gemini-4-neon' => ['Gemini 4 Neon', 1_048_576, 65_536, true, true, 0.0, 0.0, 0.0, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
    ];

    /**
     * Kimi For Coding: models.dev's `kimi-code-plan-global`, its `k2p5`/`k2p6`/`k2p7` aliases folded
     * into `kimi-for-coding`. "Kimi Coding is subscription-backed, so models.dev reports zero cost.
     * Use the equivalent Moonshot API rates to estimate the value of subscription usage"
     * (`KIMI_CODING_IMPLIED_COSTS`).
     *
     * @var array<string, array<int|string, mixed>>
     */
    private const array KIMI_CODING_MODELS = [
        // >>> generated from models.dev — rewritten by scripts/generate-models.php
        'k3' => ['Kimi K3', 1_048_576, 1_048_576, true, true, 3.0, 15.0, 0.3, 0.0, 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'k3-256k' => ['Kimi K3-256K', 262_144, 262_144, true, true, 3.0, 15.0, 0.3, 0.0, 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'k3.1-pro' => ['Kimi K3.1 Pro', 1_048_576, 1_048_576, true, true, 2.0, 10.0, 0.2, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'k3.1-pro-highspeed' => ['Kimi K3.1 Pro Highspeed', 1_048_576, 1_048_576, true, true, 4.0, 20.0, 0.2, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'k3.2-flash' => ['Kimi K3.2 Flash', 1_048_576, 1_048_576, true, true, 0.0, 0.0, 0.0, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'kimi-for-coding' => ['Kimi K2.8 Preview', 1_048_576, 32_768, true, true, 0.95, 4.0, 0.19, 0.0, 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'kimi-for-coding-highspeed' => ['Kimi For Coding HighSpeed', 262_144, 32_768, true, true, 1.9, 8.0, 0.38, 0.0],
        // <<< generated
    ];

    /**
     * Meta's Model API, on the Responses API: models.dev's `meta` entry.
     *
     * @var array<string, array<int|string, mixed>>
     */
    private const array META_MODELS = [
        // >>> generated from models.dev — rewritten by scripts/generate-models.php
        'muse-ember-1.0' => ['Muse Ember', 1_048_576, 524_288, true, true, 0.1, 0.5, 0.004, 0.0, 'tiers' => [[200_000, 0.3, 1.5, 0.012, 0.0]], 'effortLevelMap' => ['off' => null, 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'muse-ember-1.1' => ['Muse Ember 1.1', 1_048_576, 524_288, true, true, 0.07, 0.35, 0.002, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'muse-spark-1.1' => ['Muse Spark 1.1', 1_048_576, 131_072, true, true, 1.25, 4.25, 0.15, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'muse-spark-1.2' => ['Muse Spark 1.2', 1_048_576, 131_072, true, true, 1.25, 4.25, 0.15, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'muse-spark-1.3' => ['Muse Spark 1.3', 1_048_576, 131_072, true, true, 1.25, 4.25, 0.15, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'muse-wonder-1.0' => ['Muse Wonder', 1_048_576, 131_072, true, true, 4.0, 20.0, 0.2, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        // <<< generated
    ];

    /**
     * MiniMax's Anthropic-compatible API, international and China: every tool-calling model but the
     * older ones MiniMax asked to hide (`minimaxHiddenIds`).
     *
     * @var array<string, array<int|string, mixed>>
     */
    private const array MINIMAX_MODELS = [
        // >>> generated from models.dev — rewritten by scripts/generate-models.php
        'DeepSeek-Flash' => ['DeepSeek V4.1 Flash 1214', 1_000_000, 393_216, true, true, 0.15, 0.6, 0.003, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'MiniMax-M2.7' => ['MiniMax-M2.7', 204_800, 131_072, true, false, 0.3, 1.2, 0.06, 0.375],
        'MiniMax-M2.7-highspeed' => ['MiniMax-M2.7-highspeed', 204_800, 131_072, true, false, 0.6, 2.4, 0.06, 0.375],
        'MiniMax-M3' => ['MiniMax-M3', 1_000_000, 524_288, true, true, 0.3, 1.2, 0.06, 0.0, 'tiers' => [[512_000, 0.6, 2.4, 0.12, 0.0]]],
        'MiniMax-M3.1-Flash' => ['MiniMax-M3.1-Flash', 1_000_000, 524_288, true, true, 0.15, 0.6, 0.015, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'MiniMax-M4' => ['MiniMax-M4', 1_000_000, 262_144, true, true, 0.8, 3.1, 0.05, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'MiniMax-M4-Highspeed' => ['MiniMax-M4-Highspeed', 1_000_000, 262_144, true, true, 1.6, 6.2, 0.1, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        // <<< generated
    ];

    /** @var array<string, array<int|string, mixed>> */
    private const array MINIMAX_CN_MODELS = [
        // >>> generated from models.dev — rewritten by scripts/generate-models.php
        'DeepSeek-Flash' => ['DeepSeek V4.1 Flash 1214', 1_000_000, 393_216, true, true, 0.1498, 0.5993, 0.003, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'MiniMax-M2.7' => ['MiniMax-M2.7', 204_800, 131_072, true, false, 0.3137, 1.2549, 0.0627, 0.3922],
        'MiniMax-M2.7-highspeed' => ['MiniMax-M2.7-highspeed', 204_800, 131_072, true, false, 0.6275, 2.5098, 0.0627, 0.3922],
        'MiniMax-M3' => ['MiniMax-M3', 1_000_000, 524_288, true, true, 0.3137, 1.2549, 0.0627, 0.0, 'tiers' => [[512_000, 0.6275, 2.5098, 0.1255, 0.0]]],
        'MiniMax-M3.1-Flash' => ['MiniMax-M3.1-Flash', 1_000_000, 524_288, true, true, 0.1494, 0.5976, 0.0149, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'MiniMax-M4' => ['MiniMax-M4', 1_000_000, 262_144, true, true, 0.7491, 2.9963, 0.0449, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'MiniMax-M4-Highspeed' => ['MiniMax-M4-Highspeed', 1_000_000, 262_144, true, true, 1.4981, 5.9925, 0.0899, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        // <<< generated
    ];

    /**
     * Moonshot AI's own API, international and China. "Moonshot does not bill cache writes; models.dev
     * lists the input rate as cache_write for Kimi K3" — K3 is priced at `KIMI_K3_COST`.
     *
     * @var array<string, array<int|string, mixed>>
     */
    private const array MOONSHOTAI_MODELS = [
        // >>> generated from models.dev — rewritten by scripts/generate-models.php
        'kimi-k3' => ['Kimi K3', 1_048_576, 1_048_576, true, true, 3.0, 15.0, 0.3, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'kimi-k3.1-pro' => ['Kimi K3.1 Pro', 1_048_576, 1_048_576, true, true, 2.0, 10.0, 0.2, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'kimi-k3.1-pro-highspeed' => ['Kimi K3.1 Pro Highspeed', 1_048_576, 1_048_576, true, true, 4.0, 20.0, 0.2, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'kimi-k3.2-flash' => ['Kimi K3.2 Flash', 1_048_576, 1_048_576, true, true, 0.3, 1.2, 0.006, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        // <<< generated
    ];

    /** @var array<string, array<int|string, mixed>> */
    private const array MOONSHOTAI_CN_MODELS = [
        // >>> generated from models.dev — rewritten by scripts/generate-models.php
        'kimi-k2.6' => ['Kimi K2.6', 262_144, 262_144, true, true, 0.9711, 4.0337, 0.1643, 0.0],
        'kimi-k2.7-code' => ['Kimi K2.7 Code', 262_144, 262_144, true, true, 0.9711, 4.0337, 0.1942, 0.0],
        'kimi-k2.7-code-highspeed' => ['Kimi K2.7 Code HighSpeed', 262_144, 262_144, true, true, 1.9421, 8.0673, 0.3884, 0.0],
        'kimi-k3' => ['Kimi K3', 1_048_576, 1_048_576, true, true, 3.0, 15.0, 0.3, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'kimi-k3.1-pro' => ['Kimi K3.1 Pro', 1_048_576, 1_048_576, true, true, 1.9437, 10.1671, 0.1944, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'kimi-k3.1-pro-highspeed' => ['Kimi K3.1 Pro Highspeed', 1_048_576, 1_048_576, true, true, 3.8874, 20.3342, 0.1944, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'kimi-k3.2-flash' => ['Kimi K3.2 Flash', 1_048_576, 1_048_576, true, true, 0.2991, 1.1966, 0.006, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        // <<< generated
    ];

    /**
     * NVIDIA NIM: models.dev's `nvidia` models that take text in and out, under the id NIM's own
     * `/v1/models` lists (`fetchNvidiaNimModelIds()`), less `NVIDIA_NIM_UNSUPPORTED_MODELS`.
     *
     * @var array<string, array<int|string, mixed>>
     */
    private const array NVIDIA_MODELS = [
        // >>> generated from models.dev — rewritten by scripts/generate-models.php
        'minimaxai/minimax-m3.1-flash' => ['MiniMax-M3.1-Flash', 262_144, 262_144, true, true, 0.0, 0.0, 0.0, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'moonshotai/kimi-k3.1-pro' => ['Kimi K3.1 Pro', 1_048_576, 65_536, true, true, 0.0, 0.0, 0.0, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'nvidia/nemotron-3-nano-omni-30b-a3b-reasoning' => ['Nemotron 3 Nano Omni', 256_000, 65_536, true, true, 0.0, 0.0, 0.0, 0.0],
        'nvidia/nemotron-3-ultra-550b-a55b' => ['Nemotron 3 Ultra 550B A55B', 1_000_000, 65_536, true, false, 0.0, 0.0, 0.0, 0.0, 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => null, 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'nvidia/nemotron-3.5-bolt-e4b' => ['Nemotron 3.5 Bolt E4B', 65_536, 65_536, true, false, 0.0, 0.0, 0.0, 0.0],
        'nvidia/nemotron-3.5-lightning-30b-a3b' => ['Nemotron 3.5 Lightning 30B A3B', 1_048_576, 1_048_576, true, false, 0.0, 0.0, 0.0, 0.0],
        'nvidia/nemotron-3.5-super-vl-120b-a12b' => ['Nemotron 3.5 Super VL 120B A12B', 1_048_576, 131_072, true, true, 0.0, 0.0, 0.0, 0.0, 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'poolside/laguna-xs-2.1' => ['Laguna XS 2.1', 262_144, 16_384, true, false, 0.0, 0.0, 0.0, 0.0],
        'qwen/qwen4-35b-a3b' => ['Qwen4 35B-A3B', 1_048_576, 1_048_576, true, true, 0.0, 0.0, 0.0, 0.0],
        'stepfun-ai/step-5-preview' => ['Step 5 Preview', 1_048_576, 1_048_576, true, true, 0.0, 0.0, 0.0, 0.0, 'effortLevelMap' => ['off' => 'none', 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'thinkingmachines/inkling-2-mini' => ['Inkling 2 Mini', 1_048_576, 65_536, true, false, 0.0, 0.0, 0.0, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'thinkingmachines/inkling-2-small' => ['Inkling 2 Small', 1_048_576, 131_072, true, true, 0.0, 0.0, 0.0, 0.0, 'effortLevelMap' => ['off' => 'none', 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'z-ai/glm-5.3-flash' => ['GLM-5.3-Flash', 1_000_000, 131_072, true, true, 0.0, 0.0, 0.0, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        // <<< generated
    ];

    /**
     * OpenCode Zen and OpenCode Go: models.dev's `opencode` and `opencode-go`, the API per model from
     * its `provider.npm` (`@ai-sdk/openai` Responses, `@ai-sdk/anthropic` Messages, `@ai-sdk/google`
     * Gemini, anything else Chat Completions), with the generator's corrections for OpenCode Go's
     * MiniMax M2.7 and Qwen 3.5/3.6 Plus, its windows for Claude and GPT-5.4, and no GPT-5.3 Codex
     * Spark. Every request carries `x-opencode-session` (`Stream`, upstream's `opencode-headers.ts`).
     *
     * @var array<string, array<int|string, mixed>>
     */
    private const array OPENCODE_MODELS = [
        // >>> generated from models.dev — rewritten by scripts/generate-models.php
        'amazon-ergo-1.0' => ['Amazon Ergo 1.0', Api::OpenAiCompletions, 1_048_576, 131_072, true, false, 1.1, 3.3, 0.033, 1.375, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'big-pickle' => ['Big Pickle', Api::OpenAiCompletions, 200_000, 32_000, true, false, 0.0, 0.0, 0.0, 0.0],
        'claude-fable-5' => ['Claude Fable 5', Api::AnthropicMessages, 1_000_000, 128_000, true, true, 10.0, 50.0, 1.0, 12.5, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'noThinkingToggle' => true],
        'claude-fable-5-1' => ['Claude Fable 5.1', Api::AnthropicMessages, 1_000_000, 128_000, true, true, 10.0, 50.0, 0.25, 12.5, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'noThinkingToggle' => true],
        'claude-fable-5-2' => ['Claude Fable 5.2', Api::AnthropicMessages, 1_000_000, 128_000, true, true, 8.0, 40.0, 0.2, 10.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'noThinkingToggle' => true],
        'claude-haiku-4-5' => ['Claude Haiku 4.5', Api::AnthropicMessages, 200_000, 64_000, true, true, 1.0, 5.0, 0.1, 1.25],
        'claude-haiku-5-5' => ['Claude Haiku 5.5', Api::AnthropicMessages, 1_000_000, 128_000, true, true, 0.1, 0.5, 0.01, 0.125, 'tiers' => [[100_000, 0.5, 2.5, 0.05, 0.625]], 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'claude-opus-4-5' => ['Claude Opus 4.5', Api::AnthropicMessages, 200_000, 64_000, true, true, 5.0, 25.0, 0.5, 6.25, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'claude-opus-4-6' => ['Claude Opus 4.6', Api::AnthropicMessages, 1_000_000, 128_000, true, true, 5.0, 25.0, 0.5, 6.25, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'claude-opus-4-7' => ['Claude Opus 4.7', Api::AnthropicMessages, 1_000_000, 128_000, true, true, 5.0, 25.0, 0.5, 6.25, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'claude-opus-4-8' => ['Claude Opus 4.8', Api::AnthropicMessages, 1_000_000, 128_000, true, true, 5.0, 25.0, 0.5, 6.25, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'claude-opus-5' => ['Claude Opus 5', Api::AnthropicMessages, 1_000_000, 128_000, true, true, 5.0, 25.0, 0.5, 6.25, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'claude-opus-5-5' => ['Claude Opus 5.5', Api::AnthropicMessages, 1_000_000, 128_000, true, true, 4.0, 20.0, 0.2, 5.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'noThinkingToggle' => true],
        'claude-opus-5-6' => ['Claude Opus 5.6', Api::AnthropicMessages, 1_000_000, 128_000, true, true, 4.0, 20.0, 0.2, 5.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'noThinkingToggle' => true],
        'claude-sonnet-4-6' => ['Claude Sonnet 4.6', Api::AnthropicMessages, 1_000_000, 128_000, true, true, 3.0, 15.0, 0.3, 3.75, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'claude-sonnet-5' => ['Claude Sonnet 5', Api::AnthropicMessages, 1_000_000, 128_000, true, true, 2.0, 10.0, 0.2, 2.5, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'claude-sonnet-5-5' => ['Claude Sonnet 5.5', Api::AnthropicMessages, 1_000_000, 128_000, true, true, 2.0, 10.0, 0.1, 2.5, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'noThinkingToggle' => true],
        'claude-sonnet-5-6' => ['Claude Sonnet 5.6', Api::AnthropicMessages, 1_000_000, 128_000, true, true, 2.0, 10.0, 0.1, 2.5, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'noThinkingToggle' => true],
        'crux-alpha-free' => ['Crux-Alpha Free', Api::OpenAiCompletions, 1_048_576, 131_072, true, true, 0.0, 0.0, 0.0, 0.0, 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'deepseek-v4-pro' => ['DeepSeek V4 Pro', Api::OpenAiCompletions, 1_000_000, 384_000, true, false, 1.74, 3.48, 0.145, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => null, 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'deepseek-v4.1-flash' => ['DeepSeek V4.1 Flash 1214', Api::OpenAiCompletions, 1_000_000, 384_000, true, true, 0.12, 0.48, 0.0024, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'deepseek-v4.1-flash-fast' => ['DeepSeek V4.1 Flash 1214 Fast', Api::OpenAiCompletions, 1_000_000, 384_000, true, true, 0.6, 2.4, 0.012, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'deepseek-v4.1-flash-free' => ['DeepSeek V4.1 Flash 1214 Free', Api::OpenAiCompletions, 200_000, 32_000, true, true, 0.0, 0.0, 0.0, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'deepseek-v4.1-flash-ultra-fast' => ['DeepSeek V4.1 Flash 1214 Ultra Fast', Api::OpenAiCompletions, 1_000_000, 384_000, true, true, 1.2, 4.8, 0.024, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'flint-v1.1-free' => ['Flint 1.1 Free', Api::OpenAiCompletions, 262_144, 262_144, true, false, 0.0, 0.0, 0.0, 0.0],
        'gemini-3.5-flash' => ['Gemini 3.5 Flash', Api::GoogleGenerativeAi, 1_048_576, 65_536, true, true, 1.5, 9.0, 0.15, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null], 'effortLevelMap' => ['off' => null, 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'gemini-3.5-flash-lite' => ['Gemini 3.5 Flash Lite', Api::GoogleGenerativeAi, 1_048_576, 65_536, true, true, 0.3, 2.5, 0.03, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null], 'effortLevelMap' => ['off' => null, 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'gemini-3.6-flash' => ['Gemini 3.6 Flash', Api::GoogleGenerativeAi, 1_048_576, 65_536, true, true, 0.75, 3.75, 0.075, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null], 'effortLevelMap' => ['off' => null, 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'gemini-3.7-flash' => ['Gemini 3.7 Flash', Api::GoogleGenerativeAi, 1_048_576, 65_536, true, true, 0.75, 3.75, 0.075, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null], 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'gemini-3.8-flash' => ['Gemini 3.8 Flash', Api::GoogleGenerativeAi, 1_048_576, 65_536, true, true, 0.75, 3.75, 0.075, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null], 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'gemini-4-argon' => ['Gemini 4 Argon', Api::GoogleGenerativeAi, 1_048_576, 65_536, true, true, 4.0, 20.0, 0.2, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null], 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'gemini-4-carbon' => ['Gemini 4 Carbon', Api::GoogleGenerativeAi, 1_048_576, 65_536, true, true, 4.0, 20.0, 0.2, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null], 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'gemini-4-hydrogen' => ['Gemini 4 Hydrogen', Api::GoogleGenerativeAi, 1_048_576, 65_536, true, true, 1.5, 7.5, 0.075, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null], 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'gemini-4-neon' => ['Gemini 4 Neon', Api::GoogleGenerativeAi, 1_048_576, 65_536, true, true, 3.0, 15.0, 0.15, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null], 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'gemini-helium' => ['Gemini Helium', Api::GoogleGenerativeAi, 1_048_576, 65_536, true, true, 1.5, 7.5, 0.075, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null], 'effortLevelMap' => ['off' => null, 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'glm-5.3' => ['GLM-5.3', Api::OpenAiCompletions, 1_000_000, 131_072, true, false, 0.56, 1.76, 0.104, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'glm-5.3-flash' => ['GLM-5.3-Flash', Api::OpenAiCompletions, 1_000_000, 131_072, true, true, 0.15, 0.5, 0.03, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'gpt-5' => ['GPT-5', Api::OpenAiResponses, 400_000, 128_000, true, true, 1.07, 8.5, 0.107, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'gpt-5-codex' => ['GPT-5 Codex', Api::OpenAiResponses, 400_000, 128_000, true, true, 1.07, 8.5, 0.107, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'gpt-5-nano' => ['GPT-5 Nano', Api::OpenAiResponses, 400_000, 128_000, true, true, 0.05, 0.4, 0.005, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'gpt-5.1' => ['GPT-5.1', Api::OpenAiResponses, 400_000, 128_000, true, true, 1.07, 8.5, 0.107, 0.0, 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'gpt-5.1-codex' => ['GPT-5.1 Codex', Api::OpenAiResponses, 400_000, 128_000, true, true, 1.07, 8.5, 0.107, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'gpt-5.1-codex-max' => ['GPT-5.1 Codex Max', Api::OpenAiResponses, 400_000, 128_000, true, true, 1.25, 10.0, 0.125, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'gpt-5.1-codex-mini' => ['GPT-5.1 Codex Mini', Api::OpenAiResponses, 400_000, 128_000, true, true, 0.25, 2.0, 0.025, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'gpt-5.2' => ['GPT-5.2', Api::OpenAiResponses, 400_000, 128_000, true, true, 1.75, 14.0, 0.175, 0.0, 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'gpt-5.2-codex' => ['GPT-5.2 Codex', Api::OpenAiResponses, 400_000, 128_000, true, true, 1.75, 14.0, 0.175, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'gpt-5.3-codex' => ['GPT-5.3 Codex', Api::OpenAiResponses, 400_000, 128_000, true, true, 1.75, 14.0, 0.175, 0.0, 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'gpt-5.4' => ['GPT-5.4', Api::OpenAiResponses, 272_000, 128_000, true, true, 2.5, 15.0, 0.25, 0.0, 'tiers' => [[272_000, 5.0, 22.5, 0.5, 0.0]], 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'gpt-5.4-mini' => ['GPT-5.4 Mini', Api::OpenAiResponses, 400_000, 128_000, true, true, 0.75, 4.5, 0.075, 0.0, 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'gpt-5.4-nano' => ['GPT-5.4 Nano', Api::OpenAiResponses, 400_000, 128_000, true, true, 0.2, 1.25, 0.02, 0.0, 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'gpt-5.4-pro' => ['GPT-5.4 Pro', Api::OpenAiResponses, 1_050_000, 128_000, true, true, 30.0, 180.0, 30.0, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => null, 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'gpt-5.5' => ['GPT-5.5', Api::OpenAiResponses, 1_050_000, 128_000, true, true, 5.0, 30.0, 0.5, 0.0, 'tiers' => [[272_000, 10.0, 45.0, 1.0, 0.0]], 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'gpt-5.5-pro' => ['GPT-5.5 Pro', Api::OpenAiResponses, 1_050_000, 128_000, true, true, 30.0, 180.0, 30.0, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => null, 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'gpt-5.6-luna' => ['GPT-5.6 Luna', Api::OpenAiResponses, 1_050_000, 128_000, true, true, 0.2, 1.2, 0.02, 0.25, 'tiers' => [[272_000, 0.4, 1.8, 0.04, 0.5]], 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'gpt-5.6-sol' => ['GPT-5.6 Sol', Api::OpenAiResponses, 1_050_000, 128_000, true, true, 4.0, 20.0, 0.4, 5.0, 'tiers' => [[272_000, 8.0, 30.0, 0.8, 10.0]], 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'gpt-5.6-terra' => ['GPT-5.6 Terra', Api::OpenAiResponses, 1_050_000, 128_000, true, true, 2.0, 12.0, 0.2, 2.5, 'tiers' => [[272_000, 4.0, 18.0, 0.4, 5.0]], 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'gpt-6-astra' => ['GPT-6 Astra', Api::OpenAiResponses, 1_050_000, 128_000, true, true, 10.0, 50.0, 1.0, 12.5, 'tiers' => [[272_000, 20.0, 75.0, 2.0, 25.0]], 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'gpt-6-luna' => ['GPT-6 Luna', Api::OpenAiResponses, 1_050_000, 128_000, true, true, 0.1, 0.5, 0.01, 0.125, 'tiers' => [[272_000, 0.2, 0.75, 0.02, 0.25]], 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'gpt-6-sol' => ['GPT-6 Sol', Api::OpenAiResponses, 1_050_000, 128_000, true, true, 2.0, 10.0, 0.2, 2.5, 'tiers' => [[272_000, 4.0, 15.0, 0.4, 5.0]], 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'gpt-6.1-sol' => ['GPT-6.1 Sol', Api::OpenAiResponses, 1_050_000, 128_000, true, true, 2.0, 10.0, 0.1, 2.5, 'tiers' => [[272_000, 4.0, 15.0, 0.2, 5.0]], 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'gpt-6.2-astra' => ['GPT-6.2 Astra', Api::OpenAiResponses, 1_050_000, 128_000, true, true, 8.0, 40.0, 0.4, 10.0, 'tiers' => [[272_000, 16.0, 60.0, 0.8, 20.0]], 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'gpt-6.2-sol' => ['GPT-6.2 Sol', Api::OpenAiResponses, 1_050_000, 128_000, true, true, 2.0, 10.0, 0.1, 2.5, 'tiers' => [[272_000, 4.0, 15.0, 0.2, 5.0]], 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'gpt-6.3-astra' => ['GPT-6.3 Astra', Api::OpenAiResponses, 1_050_000, 128_000, true, true, 8.0, 40.0, 0.4, 10.0, 'tiers' => [[272_000, 16.0, 60.0, 0.8, 20.0]], 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'grok-4.5' => ['Grok 4.5', Api::OpenAiResponses, 500_000, 500_000, true, true, 2.0, 6.0, 0.3, 0.0, 'tiers' => [[200_000, 4.0, 12.0, 0.6, 0.0]], 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'grok-4.6' => ['Grok 4.6', Api::OpenAiResponses, 500_000, 500_000, true, true, 2.0, 6.0, 0.5, 0.0, 'tiers' => [[200_000, 4.0, 12.0, 1.0, 0.0]], 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'grok-4.7' => ['Grok 4.7', Api::OpenAiResponses, 500_000, 500_000, true, true, 2.0, 6.0, 0.5, 0.0, 'tiers' => [[200_000, 4.0, 12.0, 1.0, 0.0]], 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'grok-build-0.1' => ['Grok Build 0.1', Api::OpenAiResponses, 256_000, 256_000, true, true, 1.0, 2.0, 0.2, 0.0],
        'hy4' => ['Hy4', Api::OpenAiCompletions, 1_048_576, 65_536, true, true, 0.834, 2.501, 0.042, 0.0, 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => null, 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'hy4-flash-free' => ['Hy4.1 flash Free', Api::OpenAiCompletions, 1_048_576, 65_536, true, true, 0.0, 0.0, 0.0, 0.0, 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => null, 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'iceman-free' => ['Iceman Free', Api::OpenAiCompletions, 262_144, 131_072, true, false, 0.0, 0.0, 0.0, 0.0],
        'kimi-k3' => ['Kimi K3', Api::OpenAiCompletions, 1_048_576, 1_048_576, true, true, 3.0, 15.0, 0.3, 3.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'kimi-k3.1-pro' => ['Kimi K3.1 Pro', Api::OpenAiCompletions, 1_048_576, 1_048_576, true, true, 2.0, 10.0, 0.2, 2.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'mimo-v2.6-flash-free' => ['MiMo-V2.6-Flash Free', Api::OpenAiCompletions, 200_000, 32_000, true, true, 0.0, 0.0, 0.0, 0.0],
        'minimax-m2.5' => ['MiniMax-M2.5', Api::OpenAiCompletions, 204_800, 131_072, true, false, 0.3, 1.2, 0.06, 0.0],
        'minimax-m2.7' => ['MiniMax-M2.7', Api::OpenAiCompletions, 204_800, 131_072, true, false, 0.3, 1.2, 0.06, 0.0],
        'minimax-m3' => ['MiniMax-M3', Api::OpenAiCompletions, 512_000, 128_000, true, true, 0.3, 1.2, 0.06, 0.0],
        'minimax-m3.1-flash' => ['MiniMax M3.1 Flash', Api::OpenAiCompletions, 1_000_000, 524_288, true, true, 0.15, 0.6, 0.015, 0.15, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'mistral-large-4' => ['Mistral Large 4', Api::OpenAiCompletions, 524_288, 262_144, true, true, 0.68, 2.09, 0.07, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'muse-ember-1.0' => ['Muse Ember 1.0', Api::OpenAiResponses, 1_048_576, 270_000, true, true, 0.1, 0.5, 0.004, 0.0, 'tiers' => [[200_000, 0.3, 1.5, 0.012, 0.0]], 'effortLevelMap' => ['off' => null, 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'muse-ember-1.1' => ['Muse Ember 1.1', Api::OpenAiResponses, 1_048_576, 270_000, true, true, 0.07, 0.35, 0.002, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'muse-ember-1.1-free' => ['Muse Ember 1.1 Free', Api::OpenAiResponses, 1_048_576, 270_000, true, true, 0.0, 0.0, 0.0, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'muse-spark-1.2' => ['Muse Spark 1.2', Api::OpenAiResponses, 1_048_576, 131_072, true, true, 1.25, 4.25, 0.15, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'muse-spark-1.3' => ['Muse Spark 1.3', Api::OpenAiResponses, 1_048_576, 131_072, true, true, 1.25, 4.25, 0.15, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'muse-wonder-1.0' => ['Muse Wonder', Api::OpenAiResponses, 1_048_576, 131_072, true, true, 4.0, 20.0, 0.2, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'nemotron-3.5-lightning-free' => ['Nemotron 3.5 Lightning Free', Api::OpenAiCompletions, 262_144, 262_144, true, false, 0.0, 0.0, 0.0, 0.0],
        'nemotron-3.5-super-vl' => ['Nemotron 3.5 Super VL', Api::OpenAiCompletions, 262_144, 262_144, true, true, 0.15, 0.5, 0.02, 0.0],
        'nemotron-3.5-super-vl-free' => ['Nemotron 3.5 Super VL Free', Api::OpenAiCompletions, 1_048_576, 131_072, true, false, 0.0, 0.0, 0.0, 0.0, 'effortLevelMap' => ['off' => 'none', 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'qwen3.5-plus' => ['Qwen3.5 Plus', Api::AnthropicMessages, 262_144, 65_536, true, true, 0.2, 1.2, 0.02, 0.25],
        'qwen3.6-plus' => ['Qwen3.6 Plus', Api::AnthropicMessages, 262_144, 65_536, true, true, 0.5, 3.0, 0.05, 0.625],
        'qwen3.8-flash' => ['Qwen3.8 Flash', Api::AnthropicMessages, 1_000_000, 131_072, true, true, 0.15, 0.47, 0.016, 0.2, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => null, 'xhigh' => 'xhigh', 'max' => null]],
        'qwen3.8-max' => ['Qwen3.8 Max', Api::OpenAiCompletions, 262_144, 131_072, true, true, 2.0, 6.0, 0.25, 2.5, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => null, 'xhigh' => 'xhigh', 'max' => null]],
        'qwen3.8-omni-flash' => ['Qwen3.8 Omni Flash', Api::OpenAiCompletions, 1_000_000, 131_072, true, true, 0.113, 0.382, 0.014, 0.113, 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => null, 'xhigh' => 'xhigh', 'max' => null]],
        'subq-savant-1.4' => ['SubQ Savant 1.4', Api::OpenAiResponses, 4_194_304, 4_194_304, true, true, 0.1, 0.5, 0.01, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'subq-savant-1.5' => ['SubQ Savant 1.5', Api::OpenAiResponses, 4_194_304, 4_194_304, true, true, 0.1, 0.5, 0.01, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        // <<< generated
    ];

    /** @var array<string, array<int|string, mixed>> */
    private const array OPENCODE_GO_MODELS = [
        // >>> generated from models.dev — rewritten by scripts/generate-models.php
        'beam-contributor' => ['Beam Contributor', Api::OpenAiCompletions, 1_048_576, 131_072, true, false, 0.0, 0.0, 0.0, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'claude-haiku-5-5' => ['Claude Haiku 5.5', Api::AnthropicMessages, 1_000_000, 128_000, true, true, 0.1, 0.5, 0.01, 0.125, 'tiers' => [[100_000, 0.5, 2.5, 0.05, 0.625]], 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'deepseek-v4-pro' => ['DeepSeek V4 Pro', Api::OpenAiCompletions, 1_000_000, 384_000, true, false, 0.66, 1.98, 0.022, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => null, 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'deepseek-v4.1-flash' => ['DeepSeek V4.1 Flash 1214', Api::OpenAiCompletions, 1_000_000, 384_000, true, true, 0.15, 0.6, 0.003, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max'], 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'deepseek-v4.1-flash-fast' => ['DeepSeek V4.1 Flash 1214 Fast', Api::OpenAiCompletions, 1_000_000, 384_000, true, true, 0.3, 1.2, 0.006, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'gemini-4-argon' => ['Gemini 4 Argon', Api::GoogleGenerativeAi, 1_048_576, 65_536, true, true, 4.0, 20.0, 0.2, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null], 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'glm-5.3' => ['GLM-5.3', Api::OpenAiCompletions, 1_000_000, 131_072, true, false, 1.4, 4.4, 0.26, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'glm-5.3-flash' => ['GLM-5.3-Flash', Api::OpenAiCompletions, 1_000_000, 131_072, true, true, 0.15, 0.5, 0.03, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'glm-5.4' => ['GLM-5.4', Api::OpenAiCompletions, 1_000_000, 131_072, true, true, 1.4, 4.4, 0.26, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'gpt-5.6-luna' => ['GPT-5.6 Luna', Api::OpenAiResponses, 1_050_000, 128_000, true, true, 0.2, 1.2, 0.02, 0.25, 'tiers' => [[272_000, 0.4, 1.8, 0.04, 0.5]], 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'gpt-6-luna' => ['GPT-6 Luna', Api::OpenAiResponses, 1_050_000, 128_000, true, true, 0.1, 0.5, 0.01, 0.125, 'tiers' => [[272_000, 0.2, 0.75, 0.02, 0.25]], 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'grok-4.7' => ['Grok 4.7', Api::OpenAiResponses, 500_000, 500_000, true, true, 2.0, 6.0, 0.5, 0.0, 'tiers' => [[200_000, 4.0, 12.0, 1.0, 0.0]], 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'hy4' => ['Hy4', Api::OpenAiCompletions, 1_048_576, 65_536, true, true, 0.834, 2.501, 0.042, 0.0, 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => null, 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'hy4-flash' => ['Hy4.1 flash', Api::OpenAiCompletions, 1_048_576, 65_536, true, true, 0.07, 0.281, 0.003, 0.0, 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => null, 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'iceman-contributor-free' => ['Iceman Contributor Free', Api::OpenAiCompletions, 1_048_576, 131_072, true, false, 0.0, 0.0, 0.0, 0.0],
        'kimi-k3' => ['Kimi K3', Api::OpenAiCompletions, 1_048_576, 1_048_576, true, true, 3.0, 15.0, 0.3, 3.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => null, 'medium' => null, 'high' => null, 'xhigh' => null, 'max' => 'max']],
        'kimi-k3.1-pro' => ['Kimi K3.1 Pro', Api::OpenAiCompletions, 1_048_576, 1_048_576, true, true, 2.0, 10.0, 0.2, 2.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'kimi-k3.2-flash' => ['Kimi K3.2 Flash', Api::OpenAiCompletions, 1_048_576, 1_048_576, true, true, 0.3, 1.2, 0.006, 0.3, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'longcat-2.5' => ['LongCat-2.5', Api::OpenAiCompletions, 1_000_000, 262_144, true, true, 0.3, 1.2, 0.006, 0.0],
        'mimo-v2.6-flash' => ['MiMo-V2.6-Flash', Api::OpenAiCompletions, 1_048_576, 131_072, true, true, 0.14, 0.28, 0.0028, 0.0],
        'mimo-v2.6-pro' => ['MiMo-V2.6-Pro', Api::OpenAiCompletions, 1_048_576, 131_072, true, true, 0.435, 0.87, 0.003625, 0.0],
        'minimax-m3' => ['MiniMax-M3', Api::AnthropicMessages, 1_000_000, 131_072, true, true, 0.3, 1.2, 0.06, 0.0, 'tiers' => [[512_000, 0.6, 2.4, 0.12, 0.0]]],
        'minimax-m3.1-flash' => ['MiniMax M3.1 Flash', Api::OpenAiCompletions, 1_000_000, 524_288, true, true, 0.15, 0.6, 0.015, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'minimax-m4' => ['MiniMax M4', Api::OpenAiCompletions, 1_000_000, 262_144, true, true, 0.8, 3.1, 0.05, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'muse-ember-1.1' => ['Muse Ember 1.1', Api::OpenAiResponses, 1_048_576, 270_000, true, true, 0.07, 0.35, 0.002, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'qwen3.7-plus' => ['Qwen3.7 Plus', Api::AnthropicMessages, 1_000_000, 65_536, true, true, 0.4, 1.6, 0.04, 0.5, 'tiers' => [[256_000, 1.2, 4.8, 0.12, 1.5]]],
        'qwen3.8-flash' => ['Qwen3.8 Flash', Api::AnthropicMessages, 1_000_000, 131_072, true, true, 0.15, 0.47, 0.016, 0.2, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => null, 'xhigh' => 'xhigh', 'max' => null]],
        'qwen3.8-max' => ['Qwen3.8 Max', Api::AnthropicMessages, 1_000_000, 131_072, true, true, 2.0, 6.0, 0.25, 2.5, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => null, 'xhigh' => 'xhigh', 'max' => null]],
        'qwen4-max' => ['Qwen4 Max', Api::AnthropicMessages, 1_000_000, 262_144, true, true, 1.5, 4.5, 0.075, 1.875, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'step-5' => ['Step 5', Api::OpenAiCompletions, 1_000_000, 65_536, true, true, 1.0, 2.7, 0.1, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'subq-savant-1.4' => ['SubQ Savant 1.4', Api::OpenAiResponses, 4_194_304, 4_194_304, true, true, 0.1, 0.5, 0.01, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'subq-savant-1.5' => ['SubQ Savant 1.5', Api::OpenAiResponses, 4_194_304, 4_194_304, true, true, 0.1, 0.5, 0.01, 0.0, 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        // <<< generated
    ];

    /**
     * OpenRouter's chat models: its `/api/v1/models` listing, the models that take tools
     * (`buildOpenRouterCatalog()`), priced from its per-token prices, the level map from its
     * `reasoning` field (`getOpenRouterThinkingLevelMap()`), plus upstream's `auto` and
     * `openrouter/fusion` aliases. Its image and classifier models are another API.
     *
     * @var array<string, array<int|string, mixed>>
     */
    private const array OPENROUTER_MODELS = [
        // >>> generated from models.dev — rewritten by scripts/generate-models.php
        'aion-labs/aion-2.0' => ['AionLabs: Aion-2.0', Api::OpenAiCompletions, 131_072, 32_768, true, false, 0.8, 1.6, 0.2, 0.0, 'thinkingLevelMap' => ['off' => null]],
        'aion-labs/aion-3.0' => ['AionLabs: Aion-3.0', Api::OpenAiCompletions, 131_072, 32_768, true, false, 3.0, 6.0, 0.75, 0.0, 'thinkingLevelMap' => ['off' => null]],
        'aion-labs/aion-3.0-mini' => ['AionLabs: Aion-3.0-Mini', Api::OpenAiCompletions, 131_072, 32_768, true, false, 0.7, 1.4, 0.18, 0.0, 'thinkingLevelMap' => ['off' => null]],
        'aion-labs/aion-3.5' => ['AionLabs: Aion 3.5', Api::OpenAiCompletions, 262_144, 32_768, true, false, 3.0, 6.0, 0.75, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'aion-labs/aion-3.5-mini' => ['AionLabs: Aion 3.5 Mini', Api::OpenAiCompletions, 262_144, 32_768, true, false, 0.7, 1.4, 0.18, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'amazon/ergo-1.0' => ['Amazon Ergo', Api::OpenAiCompletions, 1_048_568, 131_072, true, false, 1.0, 3.0, 0.03, 0.0, 'thinkingLevelMap' => ['off' => null]],
        'amazon/ergo-1.0:batch' => ['Amazon Ergo (batch)', Api::OpenAiCompletions, 1_048_576, 131_072, true, false, 0.409, 1.226, 0.015, 0.0, 'thinkingLevelMap' => ['off' => null]],
        'amazon/ergo-1.0:tee' => ['Amazon Ergo (TEE)', Api::OpenAiCompletions, 1_048_576, 131_072, true, false, 1.6, 5.05, 0.0544, 0.0, 'thinkingLevelMap' => ['off' => null]],
        'amazon/nova-2-lite-v1' => ['Amazon: Nova 2 Lite', Api::OpenAiCompletions, 1_000_000, 65_535, true, true, 0.33, 2.75, 0.0, 0.0],
        'amazon/nova-lite-v1' => ['Amazon: Nova Lite 1.0', Api::OpenAiCompletions, 300_000, 5_120, false, true, 0.06, 0.24, 0.0, 0.0],
        'amazon/nova-micro-v1' => ['Amazon: Nova Micro 1.0', Api::OpenAiCompletions, 128_000, 5_120, false, false, 0.035, 0.14, 0.0, 0.0],
        'amazon/nova-pro-v1' => ['Amazon: Nova Pro 1.0', Api::OpenAiCompletions, 300_000, 5_120, false, true, 0.8, 3.2, 0.0, 0.0],
        'anthropic/claude-fable-5' => ['Anthropic: Claude Fable 5', Api::AnthropicMessages, 1_000_000, 128_000, true, true, 10.0, 50.0, 1.0, 12.5, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'noThinkingToggle' => true],
        'anthropic/claude-fable-5.1' => ['Anthropic: Claude Fable 5.1', Api::AnthropicMessages, 1_000_000, 128_000, true, true, 10.0, 50.0, 0.25, 12.5, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'noThinkingToggle' => true],
        'anthropic/claude-fable-5.1:batch' => ['Anthropic: Claude Fable 5.1 (batch)', Api::OpenAiCompletions, 1_000_000, 128_000, true, true, 5.0, 25.0, 0.125, 6.25, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'noThinkingToggle' => true],
        'anthropic/claude-fable-5.2' => ['Anthropic: Claude Fable 5.2', Api::AnthropicMessages, 1_000_000, 128_000, true, true, 8.0, 40.0, 0.2, 10.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'noThinkingToggle' => true],
        'anthropic/claude-fable-5.2:batch' => ['Anthropic: Claude Fable 5.2 (batch)', Api::OpenAiCompletions, 1_000_000, 128_000, true, true, 4.0, 20.0, 0.1, 5.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'noThinkingToggle' => true],
        'anthropic/claude-fable-5:batch' => ['Anthropic: Claude Fable 5 (batch)', Api::OpenAiCompletions, 1_000_000, 128_000, true, true, 5.0, 25.0, 0.5, 6.25, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'noThinkingToggle' => true],
        'anthropic/claude-haiku-4.5' => ['Anthropic: Claude Haiku 4.5', Api::AnthropicMessages, 200_000, 64_000, true, true, 1.0, 5.0, 0.1, 1.25],
        'anthropic/claude-haiku-4.5:batch' => ['Anthropic: Claude Haiku 4.5 (batch)', Api::OpenAiCompletions, 200_000, 64_000, true, true, 0.5, 2.5, 0.05, 0.625],
        'anthropic/claude-haiku-5.5' => ['Anthropic: Claude Haiku 5.5', Api::AnthropicMessages, 1_000_000, 128_000, true, true, 0.1, 0.5, 0.01, 0.125, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'tiers' => [[100_000, 0.5, 2.5, 0.05, 0.625]]],
        'anthropic/claude-haiku-5.5:batch' => ['Anthropic: Claude Haiku 5.5 (batch)', Api::OpenAiCompletions, 1_000_000, 128_000, true, true, 0.05, 0.25, 0.005, 0.0625, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'tiers' => [[100_000, 0.25, 1.25, 0.025, 0.3125]]],
        'anthropic/claude-mythos-5' => ['Anthropic: Claude Mythos 5', Api::AnthropicMessages, 1_000_000, 128_000, true, true, 10.0, 50.0, 1.0, 12.5, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'anthropic/claude-mythos-5.1' => ['Anthropic: Claude Mythos 5.1', Api::AnthropicMessages, 1_000_000, 128_000, true, true, 10.0, 50.0, 0.25, 12.5, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'anthropic/claude-mythos-5.2' => ['Anthropic: Claude Mythos 5.2', Api::AnthropicMessages, 1_000_000, 128_000, true, true, 8.0, 40.0, 0.2, 10.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'anthropic/claude-opus-4.1' => ['Anthropic: Claude Opus 4.1', Api::AnthropicMessages, 200_000, 32_000, true, true, 15.0, 75.0, 1.5, 18.75],
        'anthropic/claude-opus-4.5' => ['Anthropic: Claude Opus 4.5', Api::AnthropicMessages, 200_000, 64_000, true, true, 5.0, 25.0, 0.5, 6.25],
        'anthropic/claude-opus-4.5:batch' => ['Anthropic: Claude Opus 4.5 (batch)', Api::OpenAiCompletions, 200_000, 64_000, true, true, 2.5, 12.5, 0.25, 3.125],
        'anthropic/claude-opus-4.6' => ['Anthropic: Claude Opus 4.6', Api::AnthropicMessages, 1_000_000, 128_000, true, true, 5.0, 25.0, 0.5, 6.25, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'anthropic/claude-opus-4.6:batch' => ['Anthropic: Claude Opus 4.6 (batch)', Api::OpenAiCompletions, 1_000_000, 128_000, true, true, 2.5, 12.5, 0.25, 3.125, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'anthropic/claude-opus-4.7' => ['Anthropic: Claude Opus 4.7', Api::AnthropicMessages, 1_000_000, 128_000, true, true, 5.0, 25.0, 0.5, 6.25, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'anthropic/claude-opus-4.7:batch' => ['Anthropic: Claude Opus 4.7 (batch)', Api::OpenAiCompletions, 1_000_000, 128_000, true, true, 2.5, 12.5, 0.25, 3.125, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'anthropic/claude-opus-4.8' => ['Anthropic: Claude Opus 4.8', Api::AnthropicMessages, 1_000_000, 128_000, true, true, 5.0, 25.0, 0.5, 6.25, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'anthropic/claude-opus-4.8:batch' => ['Anthropic: Claude Opus 4.8 (batch)', Api::OpenAiCompletions, 1_000_000, 128_000, true, true, 2.5, 12.5, 0.25, 3.125, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'anthropic/claude-opus-5' => ['Anthropic: Claude Opus 5', Api::AnthropicMessages, 1_000_000, 128_000, true, true, 5.0, 25.0, 0.5, 6.25, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'anthropic/claude-opus-5.5' => ['Anthropic: Claude Opus 5.5', Api::AnthropicMessages, 1_000_000, 128_000, true, true, 4.0, 20.0, 0.2, 5.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'noThinkingToggle' => true],
        'anthropic/claude-opus-5.5:batch' => ['Anthropic: Claude Opus 5.5 (batch)', Api::OpenAiCompletions, 1_000_000, 128_000, true, true, 2.0, 10.0, 0.1, 2.5, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'noThinkingToggle' => true],
        'anthropic/claude-opus-5.6' => ['Anthropic: Claude Opus 5.6', Api::AnthropicMessages, 1_000_000, 128_000, true, true, 4.0, 20.0, 0.2, 5.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'noThinkingToggle' => true],
        'anthropic/claude-opus-5.6:batch' => ['Anthropic: Claude Opus 5.6 (batch)', Api::OpenAiCompletions, 1_000_000, 128_000, true, true, 2.0, 10.0, 0.1, 2.5, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'noThinkingToggle' => true],
        'anthropic/claude-opus-5:batch' => ['Anthropic: Claude Opus 5 (batch)', Api::OpenAiCompletions, 1_000_000, 128_000, true, true, 2.5, 12.5, 0.25, 3.125, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'anthropic/claude-sonnet-4.5' => ['Anthropic: Claude Sonnet 4.5', Api::AnthropicMessages, 1_000_000, 64_000, true, true, 3.0, 15.0, 0.3, 3.75],
        'anthropic/claude-sonnet-4.6' => ['Anthropic: Claude Sonnet 4.6', Api::AnthropicMessages, 1_000_000, 128_000, true, true, 3.0, 15.0, 0.3, 3.75, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'anthropic/claude-sonnet-4.6:batch' => ['Anthropic: Claude Sonnet 4.6 (batch)', Api::OpenAiCompletions, 1_000_000, 128_000, true, true, 1.5, 7.5, 0.15, 1.875, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'anthropic/claude-sonnet-5' => ['Anthropic: Claude Sonnet 5', Api::AnthropicMessages, 1_000_000, 128_000, true, true, 2.0, 10.0, 0.2, 2.5, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'anthropic/claude-sonnet-5.5' => ['Anthropic: Claude Sonnet 5.5', Api::AnthropicMessages, 1_000_000, 128_000, true, true, 2.0, 10.0, 0.1, 2.5, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'noThinkingToggle' => true],
        'anthropic/claude-sonnet-5.5:batch' => ['Anthropic: Claude Sonnet 5.5 (batch)', Api::OpenAiCompletions, 1_000_000, 128_000, true, true, 1.0, 5.0, 0.05, 1.25, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'noThinkingToggle' => true],
        'anthropic/claude-sonnet-5.6' => ['Anthropic: Claude Sonnet 5.6', Api::AnthropicMessages, 1_000_000, 128_000, true, true, 2.0, 10.0, 0.1, 2.5, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'noThinkingToggle' => true],
        'anthropic/claude-sonnet-5.6:batch' => ['Anthropic: Claude Sonnet 5.6 (batch)', Api::OpenAiCompletions, 1_000_000, 128_000, true, true, 1.0, 5.0, 0.05, 1.25, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'noThinkingToggle' => true],
        'anthropic/claude-sonnet-5:batch' => ['Anthropic: Claude Sonnet 5 (batch)', Api::OpenAiCompletions, 1_000_000, 128_000, true, true, 1.0, 5.0, 0.1, 1.25, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'auto' => ['Auto', Api::OpenAiCompletions, 2_000_000, 30_000, true, true, 0.0, 0.0, 0.0, 0.0],
        'baidu/ernie-5.5-flash-preview' => ['Baidu: ERNIE-5.5-Flash-Preview', Api::OpenAiCompletions, 1_024_000, 921_600, true, false, 0.28, 1.13, 0.028, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'baidu/ernie-light-dt-1.0-intl' => ['Baidu: ERNIE-Light-DT-1.0', Api::OpenAiCompletions, 1_024_000, 131_072, true, false, 1.13, 3.94, 0.113, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'bytedance-seed/seed-2-1-turbo' => ['ByteDance Seed: Seed 2.1 Turbo', Api::OpenAiCompletions, 262_144, 235_929, true, true, 0.5, 2.5, 0.0, 0.0],
        'bytedance-seed/seed-2.0-lite' => ['ByteDance Seed: Seed-2.0-Lite', Api::OpenAiCompletions, 262_144, 131_072, true, true, 0.25, 2.0, 0.0, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null], 'tiers' => [[128_000, 0.5, 4.0, 0.0, 0.0]]],
        'bytedance-seed/seed-2.0-mini' => ['ByteDance Seed: Seed-2.0-Mini', Api::OpenAiCompletions, 262_144, 131_072, true, true, 0.1, 0.4, 0.0, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null], 'tiers' => [[128_000, 0.2, 0.8, 0.0, 0.0]]],
        'cohere/command-a' => ['Cohere: Command A', Api::OpenAiCompletions, 256_000, 8_192, false, false, 2.5, 10.0, 0.0, 0.0],
        'cohere/command-a-plus' => ['Cohere: Command A+', Api::OpenAiCompletions, 192_000, 64_000, true, true, 0.3, 1.5, 0.15, 0.0],
        'cohere/command-r-08-2024' => ['Cohere: Command R (08-2024)', Api::OpenAiCompletions, 128_000, 4_000, false, false, 0.15, 0.6, 0.0, 0.0],
        'cohere/command-r-plus-08-2024' => ['Cohere: Command R+ (08-2024)', Api::OpenAiCompletions, 128_000, 4_000, false, false, 2.5, 10.0, 0.0, 0.0],
        'cohere/command-r7b-12-2024' => ['Cohere: Command R7B (12-2024)', Api::OpenAiCompletions, 128_000, 4_000, false, false, 0.0375, 0.15, 0.0, 0.0],
        'deepseek/deepseek-chat' => ['DeepSeek: DeepSeek V3', Api::OpenAiCompletions, 128_000, 16_000, false, false, 0.2574, 1.0287, 0.0, 0.0],
        'deepseek/deepseek-chat-v3-0324' => ['DeepSeek: DeepSeek V3 0324', Api::OpenAiCompletions, 163_840, 147_456, false, false, 0.25, 1.0, 0.0, 0.0],
        'deepseek/deepseek-chat-v3.1' => ['DeepSeek: DeepSeek V3.1', Api::OpenAiCompletions, 163_840, 147_456, true, false, 0.25, 0.95, 0.13, 0.0],
        'deepseek/deepseek-r1-0528' => ['DeepSeek: R1 0528', Api::OpenAiCompletions, 163_840, 32_768, true, false, 0.5, 2.15, 0.35, 0.0, 'thinkingLevelMap' => ['off' => null]],
        'deepseek/deepseek-v3.1-terminus' => ['DeepSeek: DeepSeek V3.1 Terminus', Api::OpenAiCompletions, 163_840, 147_456, true, false, 0.27, 1.0, 0.0, 0.0],
        'deepseek/deepseek-v3.2' => ['DeepSeek: DeepSeek V3.2', Api::OpenAiCompletions, 163_840, 147_456, true, false, 0.26, 0.38, 0.13, 0.0],
        'deepseek/deepseek-v3.2-exp' => ['DeepSeek: DeepSeek V3.2 Exp', Api::OpenAiCompletions, 163_840, 147_456, true, false, 0.27, 0.41, 0.0, 0.0],
        'deepseek/deepseek-v3.2:tee' => ['DeepSeek: DeepSeek V3.2 (TEE)', Api::OpenAiCompletions, 163_840, 65_536, true, false, 1.42, 4.7, 0.2982, 0.0],
        'deepseek/deepseek-v4-flash' => ['DeepSeek: DeepSeek V4 Flash 0423', Api::OpenAiCompletions, 1_048_576, 393_216, true, false, 0.09, 0.18, 0.018, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => null, 'medium' => null, 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'deepseek/deepseek-v4-flash-0731' => ['DeepSeek: DeepSeek V4 Flash 0731', Api::OpenAiCompletions, 1_048_576, 384_000, true, false, 0.06, 0.18, 0.015, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'deepseek/deepseek-v4-flash-0731:batch' => ['DeepSeek: DeepSeek V4 Flash 0731 (batch)', Api::OpenAiCompletions, 1_048_576, 384_000, true, false, 0.048, 0.144, 0.012, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'deepseek/deepseek-v4-flash-vision-exp' => ['DeepSeek: DeepSeek V4 Flash Vision Exp', Api::OpenAiCompletions, 1_048_576, 262_144, true, true, 0.2156, 0.6468, 0.0069, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'deepseek/deepseek-v4-pro' => ['DeepSeek: DeepSeek V4 Pro 0423', Api::OpenAiCompletions, 1_048_576, 943_718, true, false, 1.3, 2.6, 0.1, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => null, 'medium' => null, 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'deepseek/deepseek-v4-pro-0813' => ['DeepSeek: DeepSeek V4 Pro 0813', Api::OpenAiCompletions, 1_048_576, 393_216, true, false, 1.32, 3.96, 0.044, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'deepseek/deepseek-v4.1-flash' => ['DeepSeek: DeepSeek V4.1 Flash', Api::OpenAiCompletions, 1_048_576, 943_718, true, true, 0.13, 0.59, 0.002, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'deepseek/deepseek-v4.1-flash-1017' => ['DeepSeek: DeepSeek V4.1 Flash 1017', Api::OpenAiCompletions, 1_048_576, 943_718, true, true, 0.04, 0.3, 0.0111, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'deepseek/deepseek-v4.1-flash-1017:batch' => ['DeepSeek: DeepSeek V4.1 Flash 1017 (batch)', Api::OpenAiCompletions, 1_048_576, 943_718, true, true, 0.035, 0.149, 0.0029, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'deepseek/deepseek-v4.1-flash-1017:tee' => ['DeepSeek: DeepSeek V4.1 Flash 1017 (TEE)', Api::OpenAiCompletions, 1_048_576, 943_718, true, true, 0.3, 1.2, 0.006, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'deepseek/deepseek-v4.1-flash-1214' => ['DeepSeek: DeepSeek V4.1 Flash 1214', Api::OpenAiCompletions, 1_048_576, 393_216, true, true, 0.15, 0.6, 0.003, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'deepseek/deepseek-v4.1-flash-1214:batch' => ['DeepSeek: DeepSeek V4.1 Flash 1214 (batch)', Api::OpenAiCompletions, 1_048_576, 384_000, true, true, 0.05, 0.15, 0.0, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'deepseek/deepseek-v4.1-flash-1214:tee' => ['DeepSeek: DeepSeek V4.1 Flash 1214 (TEE)', Api::OpenAiCompletions, 1_048_576, 65_536, true, true, 0.21, 1.1, 0.0021, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'deepseek/deepseek-v4.1-flash:batch' => ['DeepSeek: DeepSeek V4.1 Flash (batch)', Api::OpenAiCompletions, 1_048_576, 384_000, true, true, 0.05, 0.15, 0.004, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'elorian/glimpse' => ['Elorian: Glimpse', Api::OpenAiCompletions, 262_144, 256_000, true, true, 0.6, 3.0, 0.06, 0.0],
        'fireworks/ember-1' => ['Fireworks: Ember-1', Api::OpenAiCompletions, 1_048_576, 943_718, true, true, 3.0, 15.0, 0.3, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'google/gemini-2.5-flash-lite' => ['Google: Gemini 2.5 Flash Lite', Api::OpenAiCompletions, 1_048_576, 65_535, true, true, 0.1, 0.4, 0.01, 0.083333],
        'google/gemini-3-flash-preview' => ['Google: Gemini 3 Flash Preview', Api::OpenAiCompletions, 1_048_576, 65_536, true, true, 0.5, 3.0, 0.05, 0.083333, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'google/gemini-3-flash-preview:batch' => ['Google: Gemini 3 Flash Preview (batch)', Api::OpenAiCompletions, 1_048_576, 65_536, true, true, 0.25, 1.5, 0.0, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'google/gemini-3-pro-image' => ['Google: Nano Banana Pro (Gemini 3 Pro Image)', Api::OpenAiCompletions, 65_536, 32_768, true, true, 2.0, 12.0, 0.2, 0.375, 'thinkingLevelMap' => ['off' => null]],
        'google/gemini-3.1-flash-lite' => ['Google: Gemini 3.1 Flash Lite', Api::OpenAiCompletions, 1_048_576, 65_536, true, true, 0.25, 1.5, 0.025, 0.083333, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'google/gemini-3.1-flash-lite:batch' => ['Google: Gemini 3.1 Flash Lite (batch)', Api::OpenAiCompletions, 1_048_576, 65_536, true, true, 0.125, 0.75, 0.0125, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'google/gemini-3.1-pro-preview' => ['Google: Gemini 3.1 Pro Preview', Api::OpenAiCompletions, 1_048_576, 65_536, true, true, 2.0, 12.0, 0.2, 0.375, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null], 'tiers' => [[200_000, 4.0, 18.0, 0.4, 0.375]]],
        'google/gemini-3.1-pro-preview-customtools' => ['Google: Gemini 3.1 Pro Preview Custom Tools', Api::OpenAiCompletions, 1_048_576, 65_536, true, true, 2.0, 12.0, 0.2, 0.375, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null], 'tiers' => [[200_000, 4.0, 18.0, 0.4, 0.375]]],
        'google/gemini-3.1-pro-preview:batch' => ['Google: Gemini 3.1 Pro Preview (batch)', Api::OpenAiCompletions, 1_048_576, 65_536, true, true, 1.0, 6.0, 0.0, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null], 'tiers' => [[200_000, 2.0, 9.0, 0.0, 0.0]]],
        'google/gemini-3.5-flash' => ['Google: Gemini 3.5 Flash', Api::OpenAiCompletions, 1_048_576, 65_536, true, true, 1.5, 9.0, 0.15, 0.083333, 'thinkingLevelMap' => ['off' => null, 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'google/gemini-3.5-flash-lite' => ['Google: Gemini 3.5 Flash Lite', Api::OpenAiCompletions, 1_048_576, 65_536, true, true, 0.3, 2.5, 0.03, 0.083333, 'thinkingLevelMap' => ['off' => null, 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'google/gemini-3.5-flash-lite:batch' => ['Google: Gemini 3.5 Flash Lite (batch)', Api::OpenAiCompletions, 1_048_576, 65_536, true, true, 0.15, 1.25, 0.015, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'google/gemini-3.5-flash:batch' => ['Google: Gemini 3.5 Flash (batch)', Api::OpenAiCompletions, 1_048_576, 65_536, true, true, 0.75, 4.5, 0.075, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'google/gemini-3.6-flash' => ['Google: Gemini 3.6 Flash', Api::OpenAiCompletions, 1_048_576, 65_536, true, true, 0.75, 3.75, 0.075, 0.041667, 'thinkingLevelMap' => ['off' => null, 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'google/gemini-3.6-flash:batch' => ['Google: Gemini 3.6 Flash (batch)', Api::OpenAiCompletions, 1_048_576, 65_536, true, true, 0.375, 1.875, 0.0375, 0.041667, 'thinkingLevelMap' => ['off' => null, 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'google/gemini-3.7-flash' => ['Google: Gemini 3.7 Flash', Api::OpenAiCompletions, 1_048_576, 65_536, true, true, 0.75, 3.75, 0.075, 0.041667, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'google/gemini-3.7-flash:batch' => ['Google: Gemini 3.7 Flash (batch)', Api::OpenAiCompletions, 1_048_576, 65_536, true, true, 0.375, 1.875, 0.0375, 0.041667, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'google/gemini-3.8-flash' => ['Google: Gemini 3.8 Flash', Api::OpenAiCompletions, 1_048_576, 65_536, true, true, 0.825, 4.125, 0.0825, 0.041667, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'google/gemini-3.8-flash:batch' => ['Google: Gemini 3.8 Flash (batch)', Api::OpenAiCompletions, 1_048_576, 65_536, true, true, 0.375, 1.875, 0.0375, 0.041667, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'google/gemini-4-argon' => ['Google: Gemini 4 Argon', Api::OpenAiCompletions, 1_048_576, 943_718, true, true, 4.0, 20.0, 0.2, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'google/gemini-4-argon:batch' => ['Google: Gemini 4 Argon (batch)', Api::OpenAiCompletions, 1_048_576, 32_768, true, true, 2.0, 10.0, 0.1, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'google/gemini-4-carbon' => ['Google: Gemini 4 Carbon', Api::OpenAiCompletions, 1_048_576, 943_718, true, true, 4.0, 20.0, 0.2, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'google/gemini-4-carbon:batch' => ['Google: Gemini 4 Carbon (batch)', Api::OpenAiCompletions, 1_048_576, 943_718, true, true, 2.0, 10.0, 0.1, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'google/gemini-4-hydrogen' => ['Google: Gemini 4 Hydrogen', Api::OpenAiCompletions, 1_048_576, 943_718, true, true, 1.5, 7.5, 0.075, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'google/gemini-4-hydrogen:batch' => ['Google: Gemini 4 Hydrogen (batch)', Api::OpenAiCompletions, 1_048_576, 943_718, true, true, 0.75, 3.75, 0.0375, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'google/gemini-4-neon' => ['Google: Gemini 4 Neon', Api::OpenAiCompletions, 1_048_576, 943_718, true, true, 3.0, 15.0, 0.15, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'google/gemini-4-neon:batch' => ['Google: Gemini 4 Neon (batch)', Api::OpenAiCompletions, 1_048_576, 943_718, true, true, 1.5, 7.5, 0.075, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'google/gemini-helium' => ['Google: Gemini Helium', Api::OpenAiCompletions, 1_048_576, 65_536, true, true, 1.5, 7.5, 0.075, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'google/gemini-helium:batch' => ['Google: Gemini Helium (batch)', Api::OpenAiCompletions, 1_048_576, 65_536, true, true, 0.75, 3.75, 0.0375, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'google/gemini-nano-banana-2.1' => ['Google: Nano Banana 2.1', Api::OpenAiCompletions, 65_536, 58_982, true, true, 1.5, 7.5, 0.0, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => 'minimal', 'low' => null, 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'google/gemini-nano-banana-2.1:batch' => ['Google: Nano Banana 2.1 (batch)', Api::OpenAiCompletions, 65_536, 58_982, true, true, 0.75, 3.75, 0.075, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => 'minimal', 'low' => null, 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'google/gemini-nano-banana-3' => ['Google: Nano Banana 3', Api::OpenAiCompletions, 131_072, 65_536, true, true, 1.5, 7.5, 0.0, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => 'minimal', 'low' => null, 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'google/gemini-nano-banana-3:batch' => ['Google: Nano Banana 3 (batch)', Api::OpenAiCompletions, 131_072, 65_536, true, true, 0.75, 3.75, 0.075, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => 'minimal', 'low' => null, 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'google/gemma-3-12b-it' => ['Google: Gemma 3 12B', Api::OpenAiCompletions, 131_072, 16_384, false, true, 0.05, 0.15, 0.0, 0.0],
        'google/gemma-3-27b-it' => ['Google: Gemma 3 27B', Api::OpenAiCompletions, 131_072, 117_964, false, true, 0.08, 0.45, 0.04, 0.0],
        'google/gemma-4-26b-a4b-it' => ['Google: Gemma 4 26B A4B ', Api::OpenAiCompletions, 262_144, 235_929, true, true, 0.032878, 0.120553, 0.009225, 0.0],
        'google/gemma-4-26b-a4b-it:free' => ['Google: Gemma 4 26B A4B  (free)', Api::OpenAiCompletions, 262_144, 32_768, true, true, 0.0, 0.0, 0.0, 0.0],
        'google/gemma-4-26b-a4b-it:tee' => ['Google: Gemma 4 26B A4B  (TEE)', Api::OpenAiCompletions, 262_144, 235_929, true, true, 0.032, 0.117, 0.00864, 0.0],
        'google/gemma-4-31b-it' => ['Google: Gemma 4 31B', Api::OpenAiCompletions, 262_144, 16_384, true, true, 0.079, 0.132, 0.039, 0.0],
        'google/gemma-4-31b-it:free' => ['Google: Gemma 4 31B (free)', Api::OpenAiCompletions, 262_144, 32_768, true, true, 0.0, 0.0, 0.0, 0.0],
        'google/gemma-4-31b-it:tee' => ['Google: Gemma 4 31B (TEE)', Api::OpenAiCompletions, 131_072, 65_536, true, true, 0.095, 0.29, 0.05605, 0.0],
        'ibm-granite/granite-4.2-8b' => ['IBM: Granite 4.2 8B', Api::OpenAiCompletions, 131_072, 117_964, true, false, 0.06, 0.15, 0.015, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'inclusionai/ling-3.1-flash' => ['inclusionAI: Ling 3.1 Flash', Api::OpenAiCompletions, 1_048_576, 262_144, true, false, 0.4, 1.2, 0.08, 0.0],
        'inclusionai/ling-3.2-air' => ['inclusionAI: Ling 3.2 Air', Api::OpenAiCompletions, 262_144, 32_768, true, true, 0.5, 1.0, 0.05, 0.0],
        'inclusionai/ling-3.2-flash' => ['inclusionAI: Ling 3.2 Flash', Api::OpenAiCompletions, 262_144, 235_929, true, true, 0.3, 0.9, 0.06, 0.0],
        'inclusionai/lingsante-3.1-air-vl' => ['inclusionAI: LingSante 3.1 Air VL', Api::OpenAiCompletions, 131_072, 32_768, true, true, 0.12, 0.36, 0.024, 0.0],
        'kt/midm-k-3.0-pro' => ['KT: Mi:dm K 3.0 Pro', Api::OpenAiCompletions, 261_795, 235_615, true, false, 0.2, 0.8, 0.04, 0.0],
        'liquid/lfm-2.5-24b-a2b' => ['LiquidAI: LFM2.5-24B-A2B', Api::OpenAiCompletions, 128_000, 8_192, true, false, 0.05, 0.7, 0.025, 0.0, 'thinkingLevelMap' => ['off' => null]],
        'liquid/lfm-3-1.7b' => ['LiquidAI: LFM3-1.7B', Api::OpenAiCompletions, 262_144, 8_192, true, false, 0.08, 0.2, 0.02, 0.0, 'thinkingLevelMap' => ['off' => null]],
        'liquid/lfm-3-1.7b:free' => ['LiquidAI: LFM3-1.7B (free)', Api::OpenAiCompletions, 262_144, 8_192, true, false, 0.0, 0.0, 0.0, 0.0, 'thinkingLevelMap' => ['off' => null]],
        'meta-llama/llama-3.1-70b-instruct' => ['Meta: Llama 3.1 70B Instruct', Api::OpenAiCompletions, 131_072, 8_192, false, false, 0.72, 0.72, 0.0, 0.0],
        'meta-llama/llama-3.1-8b-instruct' => ['Meta: Llama 3.1 8B Instruct', Api::OpenAiCompletions, 131_072, 117_964, false, false, 0.05, 0.08, 0.025, 0.0],
        'meta-llama/llama-3.3-70b-instruct' => ['Meta: Llama 3.3 70B Instruct', Api::OpenAiCompletions, 131_072, 32_768, false, false, 0.59, 0.79, 0.295, 0.0],
        'meta-llama/llama-4-maverick' => ['Meta: Llama 4 Maverick', Api::OpenAiCompletions, 524_288, 32_768, false, true, 0.35, 1.0, 0.17, 0.0],
        'meta-llama/llama-4-scout' => ['Meta: Llama 4 Scout', Api::OpenAiCompletions, 327_680, 16_384, false, true, 0.1, 0.3, 0.0, 0.0],
        'meta/muse-ember' => ['Meta: Muse Ember', Api::OpenAiCompletions, 1_048_576, 524_288, true, true, 0.1, 0.5, 0.004, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'meta/muse-ember-1.1' => ['Meta: Muse Ember 1.1', Api::OpenAiCompletions, 1_048_576, 943_718, true, true, 0.07, 0.35, 0.002, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'meta/muse-glimmer-1.5' => ['Meta: Muse Glimmer 1.5', Api::OpenAiCompletions, 1_048_576, 943_718, true, true, 0.3, 1.2, 0.04, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'meta/muse-glimmer-1.5:tee' => ['Meta: Muse Glimmer 1.5 (TEE)', Api::OpenAiCompletions, 1_048_576, 65_536, true, true, 0.3, 1.2, 0.039, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'meta/muse-glimmer-30b' => ['Meta: Muse Glimmer 30B', Api::OpenAiCompletions, 131_072, 16_384, true, true, 0.3, 1.2, 0.04, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'meta/muse-glimmer-30b:batch' => ['Meta: Muse Glimmer 30B (batch)', Api::OpenAiCompletions, 131_072, 16_384, true, true, 0.24, 0.96, 0.032, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'meta/muse-spark-1.1' => ['Meta: Muse Spark 1.1', Api::OpenAiCompletions, 1_048_576, 943_718, true, true, 1.25, 4.25, 0.15, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'meta/muse-spark-1.2' => ['Meta: Muse Spark 1.2', Api::OpenAiCompletions, 1_048_576, 943_718, true, true, 1.25, 4.25, 0.15, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'meta/muse-spark-1.3' => ['Meta: Muse Spark 1.3', Api::OpenAiCompletions, 1_048_576, 943_718, true, true, 1.25, 4.25, 0.15, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'meta/muse-spark-open' => ['Meta: Muse Spark Open', Api::OpenAiCompletions, 1_048_576, 943_718, true, true, 1.25, 4.25, 0.15, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'meta/muse-wonder' => ['Meta: Muse Wonder', Api::OpenAiCompletions, 1_048_576, 943_718, true, true, 4.0, 20.0, 0.2, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'minimax/minimax-m2.5' => ['MiniMax: MiniMax M2.5', Api::OpenAiCompletions, 65_536, 58_982, true, false, 0.3, 1.2, 0.06, 0.0, 'thinkingLevelMap' => ['off' => null]],
        'minimax/minimax-m2.7' => ['MiniMax: MiniMax M2.7', Api::OpenAiCompletions, 196_608, 131_072, true, false, 0.6, 1.8, 0.0, 0.0, 'thinkingLevelMap' => ['off' => null]],
        'minimax/minimax-m3' => ['MiniMax: MiniMax M3', Api::OpenAiCompletions, 524_288, 512_000, true, true, 0.3, 1.2, 0.06, 0.0],
        'minimax/minimax-m3.1-flash' => ['MiniMax: MiniMax M3.1 Flash', Api::OpenAiCompletions, 1_048_576, 524_288, true, true, 0.15, 0.6, 0.015, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'minimax/minimax-m3:batch' => ['MiniMax: MiniMax M3 (batch)', Api::OpenAiCompletions, 524_288, 512_000, true, true, 0.224, 0.88, 0.0448, 0.0],
        'minimax/minimax-m4' => ['MiniMax: MiniMax M4', Api::OpenAiCompletions, 1_000_000, 524_288, true, true, 0.8, 3.1, 0.05, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'mistralai/ministral-14b-2512' => ['Mistral: Ministral 3 14B 2512', Api::OpenAiCompletions, 262_144, 209_715, false, true, 0.2, 0.2, 0.02, 0.0],
        'mistralai/ministral-3b-2512' => ['Mistral: Ministral 3 3B 2512', Api::OpenAiCompletions, 131_072, 104_857, false, true, 0.1, 0.1, 0.01, 0.0],
        'mistralai/ministral-8b-2512' => ['Mistral: Ministral 3 8B 2512', Api::OpenAiCompletions, 262_144, 209_715, false, true, 0.15, 0.15, 0.015, 0.0],
        'mistralai/ministral-8b-2512:batch' => ['Mistral: Ministral 3 8B 2512 (batch)', Api::OpenAiCompletions, 262_144, 209_715, false, true, 0.075, 0.075, 0.0075, 0.0],
        'mistralai/mistral-5-flash' => ['Mistral: Mistral 5 Flash', Api::OpenAiCompletions, 1_048_576, 262_144, true, true, 0.084, 0.24, 0.01, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'mistralai/mistral-5-nano' => ['Mistral: Mistral 5 Nano', Api::OpenAiCompletions, 1_048_576, 262_144, true, true, 0.042, 0.12, 0.005, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'mistralai/mistral-large-2512' => ['Mistral: Mistral Large 3 2512', Api::OpenAiCompletions, 262_144, 209_715, false, true, 0.5, 1.5, 0.0, 0.0],
        'mistralai/mistral-large-2512:batch' => ['Mistral: Mistral Large 3 2512 (batch)', Api::OpenAiCompletions, 262_144, 209_715, false, true, 0.25, 0.75, 0.025, 0.0],
        'mistralai/mistral-large-4-0' => ['Mistral: Mistral Large 4', Api::OpenAiCompletions, 1_048_576, 262_144, true, true, 0.7, 2.1, 0.07, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => null, 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'mistralai/mistral-medium-3-5' => ['Mistral: Mistral Medium 3.5', Api::OpenAiCompletions, 262_144, 209_715, true, true, 1.5, 7.5, 0.0, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => null, 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'mistralai/mistral-medium-3-5:batch' => ['Mistral: Mistral Medium 3.5 (batch)', Api::OpenAiCompletions, 262_144, 209_715, true, true, 0.75, 3.75, 0.0, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => null, 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'mistralai/mistral-nemo' => ['Mistral: Mistral Nemo', Api::OpenAiCompletions, 131_072, 16_384, false, false, 0.029, 0.03, 0.0, 0.0],
        'mistralai/mistral-nemo:tee' => ['Mistral: Mistral Nemo (TEE)', Api::OpenAiCompletions, 131_072, 65_536, false, false, 0.03, 0.03, 0.015, 0.0],
        'mistralai/mistral-small-2603' => ['Mistral: Mistral Small 4', Api::OpenAiCompletions, 262_144, 209_715, true, true, 0.15, 0.6, 0.015, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => null, 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'mistralai/mistral-small-2603:batch' => ['Mistral: Mistral Small 4 (batch)', Api::OpenAiCompletions, 262_144, 209_715, true, true, 0.075, 0.3, 0.0075, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => null, 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'mistralai/mistral-small-3.1-24b-instruct' => ['Mistral: Mistral Small 3.1 24B', Api::OpenAiCompletions, 128_000, 102_400, false, true, 0.351, 0.555, 0.0, 0.0],
        'mistralai/mistral-small-3.2-24b-instruct' => ['Mistral: Mistral Small 3.2 24B', Api::OpenAiCompletions, 128_000, 16_384, false, true, 0.075, 0.2, 0.0, 0.0],
        'mistralai/voxtral-small-24b-2507' => ['Mistral: Voxtral Small 24B 2507', Api::OpenAiCompletions, 32_768, 26_214, false, false, 0.1, 0.3, 0.01, 0.0],
        'moonshotai/kimi-k2.5' => ['MoonshotAI: Kimi K2.5', Api::OpenAiCompletions, 262_144, 4_096, true, true, 0.41, 2.06, 0.07, 0.0],
        'moonshotai/kimi-k2.6' => ['MoonshotAI: Kimi K2.6', Api::OpenAiCompletions, 262_144, 235_929, true, true, 0.65, 3.41, 0.15, 0.0],
        'moonshotai/kimi-k2.7-code' => ['MoonshotAI: Kimi K2.7 Code', Api::OpenAiCompletions, 262_144, 235_929, true, true, 0.63, 3.5, 0.15, 0.0, 'thinkingLevelMap' => ['off' => null]],
        'moonshotai/kimi-k3' => ['MoonshotAI: Kimi K3', Api::OpenAiCompletions, 1_048_576, 131_072, true, true, 0.192, 15.9, 0.182, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'moonshotai/kimi-k3.1-pro' => ['MoonshotAI: Kimi K3.1 Pro', Api::OpenAiCompletions, 1_048_576, 131_072, true, true, 0.3, 8.0, 0.15, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'moonshotai/kimi-k3.1-pro:batch' => ['MoonshotAI: Kimi K3.1 Pro (batch)', Api::OpenAiCompletions, 1_048_576, 131_072, true, true, 0.372, 5.583, 0.1, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'moonshotai/kimi-k3.1-pro:tee' => ['MoonshotAI: Kimi K3.1 Pro (TEE)', Api::OpenAiCompletions, 1_048_576, 131_072, true, true, 2.7, 13.5, 0.27, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'moonshotai/kimi-k3.2-flash' => ['MoonshotAI: Kimi K3.2 Flash', Api::OpenAiCompletions, 1_048_576, 131_072, true, true, 0.3, 1.2, 0.006, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'moonshotai/kimi-k3:batch' => ['MoonshotAI: Kimi K3 (batch)', Api::OpenAiCompletions, 1_048_576, 16_384, true, true, 2.28, 11.4, 0.228, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'motif-technologies/motif-3' => ['Motif Technologies: Motif 3', Api::OpenAiCompletions, 262_144, 235_929, true, false, 0.3, 1.2, 0.06, 0.0],
        'nex-agi/nex-ic' => ['Nex AGI: Nex-IC', Api::OpenAiCompletions, 262_144, 235_929, true, true, 0.6, 2.4, 0.012, 0.0],
        'nvidia/nemotron-3-nano-omni-30b-a3b-reasoning:free' => ['NVIDIA: Nemotron 3 Nano Omni (free)', Api::OpenAiCompletions, 256_000, 65_536, true, true, 0.0, 0.0, 0.0, 0.0],
        'nvidia/nemotron-3-super-120b-a12b' => ['NVIDIA: Nemotron 3 Super', Api::OpenAiCompletions, 262_144, 16_384, true, false, 0.075, 0.4, 0.0, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => null, 'xhigh' => null, 'max' => null]],
        'nvidia/nemotron-3-ultra-550b-a55b' => ['NVIDIA: Nemotron 3 Ultra', Api::OpenAiCompletions, 262_144, 235_929, true, false, 0.3, 1.2, 0.06, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => null, 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'nvidia/nemotron-3-ultra-550b-a55b:free' => ['NVIDIA: Nemotron 3 Ultra (free)', Api::OpenAiCompletions, 1_000_000, 65_536, true, false, 0.0, 0.0, 0.0, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => null, 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'nvidia/nemotron-3.5-lightning' => ['NVIDIA: Nemotron 3.5 Lightning', Api::OpenAiCompletions, 262_144, 235_929, true, false, 0.05, 0.16, 0.01, 0.0],
        'nvidia/nemotron-3.5-lightning:free' => ['NVIDIA: Nemotron 3.5 Lightning (free)', Api::OpenAiCompletions, 1_000_000, 65_536, true, false, 0.0, 0.0, 0.0, 0.0],
        'nvidia/nemotron-3.5-super-vl' => ['NVIDIA: Nemotron 3.5 Super VL', Api::OpenAiCompletions, 1_048_576, 943_718, true, true, 0.15, 0.47, 0.02, 0.0],
        'nvidia/nemotron-3.5-super-vl:free' => ['NVIDIA: Nemotron 3.5 Super VL (free)', Api::OpenAiCompletions, 1_000_000, 131_072, true, true, 0.0, 0.0, 0.0, 0.0],
        'openai/gpt-4.1' => ['OpenAI: GPT-4.1', Api::OpenAiCompletions, 1_047_576, 32_768, false, true, 2.0, 8.0, 0.5, 0.0],
        'openai/gpt-4.1-mini' => ['OpenAI: GPT-4.1 Mini', Api::OpenAiCompletions, 1_047_576, 32_768, false, true, 0.4, 1.6, 0.1, 0.0],
        'openai/gpt-4.1-mini:batch' => ['OpenAI: GPT-4.1 Mini (batch)', Api::OpenAiCompletions, 1_047_576, 32_768, false, true, 0.2, 0.8, 0.0, 0.0],
        'openai/gpt-4.1-nano' => ['OpenAI: GPT-4.1 Nano', Api::OpenAiCompletions, 1_047_576, 942_818, false, true, 0.1, 0.4, 0.03, 0.0],
        'openai/gpt-4.1:batch' => ['OpenAI: GPT-4.1 (batch)', Api::OpenAiCompletions, 1_047_576, 32_768, false, true, 1.0, 4.0, 0.0, 0.0],
        'openai/gpt-4o' => ['OpenAI: GPT-4o', Api::OpenAiCompletions, 128_000, 16_384, false, true, 2.5, 10.0, 1.25, 0.0],
        'openai/gpt-4o-2024-05-13' => ['OpenAI: GPT-4o (2024-05-13)', Api::OpenAiCompletions, 128_000, 4_096, false, true, 5.0, 15.0, 0.0, 0.0],
        'openai/gpt-4o-2024-08-06' => ['OpenAI: GPT-4o (2024-08-06)', Api::OpenAiCompletions, 128_000, 16_384, false, true, 2.5, 10.0, 1.25, 0.0],
        'openai/gpt-4o-2024-11-20' => ['OpenAI: GPT-4o (2024-11-20)', Api::OpenAiCompletions, 128_000, 16_384, false, true, 2.5, 10.0, 1.25, 0.0],
        'openai/gpt-4o-mini' => ['OpenAI: GPT-4o-mini', Api::OpenAiCompletions, 128_000, 16_384, false, true, 0.15, 0.6, 0.075, 0.0],
        'openai/gpt-4o-mini-2024-07-18' => ['OpenAI: GPT-4o-mini (2024-07-18)', Api::OpenAiCompletions, 128_000, 16_384, false, true, 0.15, 0.6, 0.075, 0.0],
        'openai/gpt-4o-mini:batch' => ['OpenAI: GPT-4o-mini (batch)', Api::OpenAiCompletions, 128_000, 16_384, false, true, 0.075, 0.3, 0.0, 0.0],
        'openai/gpt-4o:batch' => ['OpenAI: GPT-4o (batch)', Api::OpenAiCompletions, 128_000, 16_384, false, true, 1.25, 5.0, 0.0, 0.0],
        'openai/gpt-5' => ['OpenAI: GPT-5', Api::OpenAiCompletions, 400_000, 128_000, true, true, 1.25, 10.0, 0.125, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'openai/gpt-5-mini' => ['OpenAI: GPT-5 Mini', Api::OpenAiCompletions, 400_000, 360_000, true, true, 0.25, 2.0, 0.03, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'openai/gpt-5-nano' => ['OpenAI: GPT-5 Nano', Api::OpenAiCompletions, 400_000, 360_000, true, true, 0.05, 0.4, 0.01, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'openai/gpt-5.1' => ['OpenAI: GPT-5.1', Api::OpenAiCompletions, 400_000, 128_000, true, true, 1.25, 10.0, 0.125, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'openai/gpt-5.1-codex' => ['OpenAI: GPT-5.1-Codex', Api::OpenAiCompletions, 400_000, 128_000, true, true, 1.25, 10.0, 0.13, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'openai/gpt-5.1-codex-max' => ['OpenAI: GPT-5.1-Codex-Max', Api::OpenAiCompletions, 400_000, 128_000, true, true, 1.25, 10.0, 0.125, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'openai/gpt-5.1-codex-mini' => ['OpenAI: GPT-5.1-Codex-Mini', Api::OpenAiCompletions, 400_000, 128_000, true, true, 0.25, 2.0, 0.03, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'openai/gpt-5.1:batch' => ['OpenAI: GPT-5.1 (batch)', Api::OpenAiCompletions, 400_000, 128_000, true, true, 0.625, 5.0, 0.0625, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'openai/gpt-5.2' => ['OpenAI: GPT-5.2', Api::OpenAiCompletions, 400_000, 128_000, true, true, 1.75, 14.0, 0.175, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'openai/gpt-5.2-chat' => ['OpenAI: GPT-5.2 Chat', Api::OpenAiCompletions, 128_000, 32_000, false, true, 1.75, 14.0, 0.175, 0.0],
        'openai/gpt-5.2-codex' => ['OpenAI: GPT-5.2-Codex', Api::OpenAiCompletions, 400_000, 128_000, true, true, 1.75, 14.0, 0.175, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'openai/gpt-5.2-pro' => ['OpenAI: GPT-5.2 Pro', Api::OpenAiCompletions, 400_000, 128_000, true, true, 21.0, 168.0, 0.0, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => null, 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'openai/gpt-5.2-pro:batch' => ['OpenAI: GPT-5.2 Pro (batch)', Api::OpenAiCompletions, 400_000, 128_000, true, true, 10.5, 84.0, 0.0, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => null, 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'openai/gpt-5.2:batch' => ['OpenAI: GPT-5.2 (batch)', Api::OpenAiCompletions, 400_000, 128_000, true, true, 0.875, 7.0, 0.0875, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'openai/gpt-5.3-codex' => ['OpenAI: GPT-5.3-Codex', Api::OpenAiCompletions, 400_000, 128_000, true, true, 1.75, 14.0, 0.175, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'openai/gpt-5.4' => ['OpenAI: GPT-5.4', Api::OpenAiCompletions, 1_050_000, 128_000, true, true, 2.5, 15.0, 0.25, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null], 'tiers' => [[272_000, 5.0, 22.5, 0.5, 0.0]]],
        'openai/gpt-5.4-mini' => ['OpenAI: GPT-5.4 Mini', Api::OpenAiCompletions, 400_000, 128_000, true, true, 0.75, 4.5, 0.075, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'openai/gpt-5.4-mini:batch' => ['OpenAI: GPT-5.4 Mini (batch)', Api::OpenAiCompletions, 400_000, 128_000, true, true, 0.375, 2.25, 0.0375, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'openai/gpt-5.4-nano' => ['OpenAI: GPT-5.4 Nano', Api::OpenAiCompletions, 400_000, 128_000, true, true, 0.2, 1.25, 0.02, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'openai/gpt-5.4-nano:batch' => ['OpenAI: GPT-5.4 Nano (batch)', Api::OpenAiCompletions, 400_000, 128_000, true, true, 0.1, 0.625, 0.01, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'openai/gpt-5.4-pro' => ['OpenAI: GPT-5.4 Pro', Api::OpenAiCompletions, 1_050_000, 128_000, true, true, 30.0, 180.0, 0.0, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => null, 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null], 'tiers' => [[272_000, 60.0, 270.0, 0.0, 0.0]]],
        'openai/gpt-5.4-pro:batch' => ['OpenAI: GPT-5.4 Pro (batch)', Api::OpenAiCompletions, 1_050_000, 128_000, true, true, 15.0, 90.0, 0.0, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => null, 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null], 'tiers' => [[272_000, 30.0, 135.0, 0.0, 0.0]]],
        'openai/gpt-5.4:batch' => ['OpenAI: GPT-5.4 (batch)', Api::OpenAiCompletions, 1_050_000, 128_000, true, true, 1.25, 7.5, 0.125, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null], 'tiers' => [[272_000, 2.5, 11.25, 0.25, 0.0]]],
        'openai/gpt-5.5' => ['OpenAI: GPT-5.5', Api::OpenAiCompletions, 1_050_000, 128_000, true, true, 5.0, 30.0, 0.5, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null], 'tiers' => [[272_000, 10.0, 45.0, 1.0, 0.0]]],
        'openai/gpt-5.5-pro' => ['OpenAI: GPT-5.5 Pro', Api::OpenAiCompletions, 1_050_000, 128_000, true, true, 30.0, 180.0, 0.0, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => null, 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null], 'tiers' => [[272_000, 60.0, 270.0, 0.0, 0.0]]],
        'openai/gpt-5.5-pro:batch' => ['OpenAI: GPT-5.5 Pro (batch)', Api::OpenAiCompletions, 1_050_000, 128_000, true, true, 15.0, 90.0, 0.0, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => null, 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null], 'tiers' => [[272_000, 30.0, 135.0, 0.0, 0.0]]],
        'openai/gpt-5.5:batch' => ['OpenAI: GPT-5.5 (batch)', Api::OpenAiCompletions, 1_050_000, 128_000, true, true, 2.5, 15.0, 0.25, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null], 'tiers' => [[272_000, 5.0, 22.5, 0.5, 0.0]]],
        'openai/gpt-5.6-cyber' => ['OpenAI: GPT-5.6 Cyber', Api::OpenAiCompletions, 400_000, 128_000, true, true, 12.5, 75.0, 1.25, 15.625, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'tiers' => [[272_000, 25.0, 112.5, 2.5, 31.25]]],
        'openai/gpt-5.6-luna' => ['OpenAI: GPT-5.6 Luna', Api::OpenAiCompletions, 1_050_000, 128_000, true, true, 0.2, 1.2, 0.02, 0.25, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'tiers' => [[272_000, 0.4, 1.8, 0.04, 0.5]]],
        'openai/gpt-5.6-luna-pro' => ['OpenAI: GPT-5.6 Luna Pro', Api::OpenAiCompletions, 1_050_000, 128_000, true, true, 0.2, 1.2, 0.02, 0.25, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'tiers' => [[272_000, 0.4, 1.8, 0.04, 0.5]]],
        'openai/gpt-5.6-luna-pro:batch' => ['OpenAI: GPT-5.6 Luna Pro (batch)', Api::OpenAiCompletions, 1_050_000, 128_000, true, true, 0.1, 0.6, 0.01, 0.125, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'tiers' => [[272_000, 0.2, 0.9, 0.02, 0.25]]],
        'openai/gpt-5.6-luna:batch' => ['OpenAI: GPT-5.6 Luna (batch)', Api::OpenAiCompletions, 1_050_000, 128_000, true, true, 0.1, 0.6, 0.01, 0.125, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'tiers' => [[272_000, 0.2, 0.9, 0.02, 0.25]]],
        'openai/gpt-5.6-sol' => ['OpenAI: GPT-5.6 Sol', Api::OpenAiCompletions, 1_050_000, 128_000, true, true, 5.5, 33.0, 0.55, 6.875, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'tiers' => [[272_000, 11.0, 49.5, 1.1, 13.75]]],
        'openai/gpt-5.6-sol-pro' => ['OpenAI: GPT-5.6 Sol Pro', Api::OpenAiCompletions, 1_050_000, 128_000, true, true, 5.0, 30.0, 0.5, 6.25, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'tiers' => [[272_000, 10.0, 45.0, 1.0, 12.5]]],
        'openai/gpt-5.6-sol-pro:batch' => ['OpenAI: GPT-5.6 Sol Pro (batch)', Api::OpenAiCompletions, 1_050_000, 128_000, true, true, 2.5, 15.0, 0.25, 3.125, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'tiers' => [[272_000, 5.0, 22.5, 0.5, 6.25]]],
        'openai/gpt-5.6-sol:batch' => ['OpenAI: GPT-5.6 Sol (batch)', Api::OpenAiCompletions, 1_050_000, 128_000, true, true, 2.5, 15.0, 0.25, 3.125, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'tiers' => [[272_000, 5.0, 22.5, 0.5, 6.25]]],
        'openai/gpt-5.6-terra' => ['OpenAI: GPT-5.6 Terra', Api::OpenAiCompletions, 1_050_000, 128_000, true, true, 2.0, 12.0, 0.2, 2.5, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'tiers' => [[272_000, 4.0, 18.0, 0.4, 5.0]]],
        'openai/gpt-5.6-terra-pro' => ['OpenAI: GPT-5.6 Terra Pro', Api::OpenAiCompletions, 1_050_000, 128_000, true, true, 2.0, 12.0, 0.2, 2.5, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'tiers' => [[272_000, 4.0, 18.0, 0.4, 5.0]]],
        'openai/gpt-5.6-terra-pro:batch' => ['OpenAI: GPT-5.6 Terra Pro (batch)', Api::OpenAiCompletions, 1_050_000, 128_000, true, true, 1.0, 6.0, 0.1, 1.25, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'tiers' => [[272_000, 2.0, 9.0, 0.2, 2.5]]],
        'openai/gpt-5.6-terra:batch' => ['OpenAI: GPT-5.6 Terra (batch)', Api::OpenAiCompletions, 1_050_000, 128_000, true, true, 1.0, 6.0, 0.1, 1.25, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'tiers' => [[272_000, 2.0, 9.0, 0.2, 2.5]]],
        'openai/gpt-6-astra' => ['OpenAI: GPT-6 Astra', Api::OpenAiCompletions, 1_050_000, 128_000, true, true, 10.0, 50.0, 1.0, 12.5, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'tiers' => [[272_000, 20.0, 75.0, 2.0, 25.0]]],
        'openai/gpt-6-astra-pro' => ['OpenAI: GPT-6 Astra Pro', Api::OpenAiCompletions, 1_050_000, 128_000, true, true, 10.0, 50.0, 1.0, 12.5, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'tiers' => [[272_000, 20.0, 75.0, 2.0, 25.0]]],
        'openai/gpt-6-astra-pro:batch' => ['OpenAI: GPT-6 Astra Pro (batch)', Api::OpenAiCompletions, 1_050_000, 128_000, true, true, 5.0, 25.0, 0.5, 6.25, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'tiers' => [[272_000, 10.0, 37.5, 1.0, 12.5]]],
        'openai/gpt-6-astra:batch' => ['OpenAI: GPT-6 Astra (batch)', Api::OpenAiCompletions, 1_050_000, 128_000, true, true, 5.0, 25.0, 0.5, 6.25, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'tiers' => [[272_000, 10.0, 37.5, 1.0, 12.5]]],
        'openai/gpt-6-luna' => ['OpenAI: GPT-6 Luna', Api::OpenAiCompletions, 1_050_000, 128_000, true, true, 0.1, 0.5, 0.01, 0.125, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'tiers' => [[272_000, 0.2, 0.75, 0.02, 0.25]]],
        'openai/gpt-6-luna-pro' => ['OpenAI: GPT-6 Luna Pro', Api::OpenAiCompletions, 1_050_000, 128_000, true, true, 0.1, 0.5, 0.01, 0.125, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'tiers' => [[272_000, 0.2, 0.75, 0.02, 0.25]]],
        'openai/gpt-6-luna-pro:batch' => ['OpenAI: GPT-6 Luna Pro (batch)', Api::OpenAiCompletions, 1_050_000, 128_000, true, true, 0.05, 0.25, 0.005, 0.0625, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'tiers' => [[272_000, 0.1, 0.375, 0.01, 0.125]]],
        'openai/gpt-6-luna:batch' => ['OpenAI: GPT-6 Luna (batch)', Api::OpenAiCompletions, 1_050_000, 128_000, true, true, 0.05, 0.25, 0.005, 0.0625, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'tiers' => [[272_000, 0.1, 0.375, 0.01, 0.125]]],
        'openai/gpt-6-sol' => ['OpenAI: GPT-6 Sol', Api::OpenAiCompletions, 1_050_000, 128_000, true, true, 2.0, 10.0, 0.2, 2.5, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'tiers' => [[272_000, 4.0, 15.0, 0.4, 5.0]]],
        'openai/gpt-6-sol-pro' => ['OpenAI: GPT-6 Sol Pro', Api::OpenAiCompletions, 1_050_000, 128_000, true, true, 2.0, 10.0, 0.2, 2.5, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'tiers' => [[272_000, 4.0, 15.0, 0.4, 5.0]]],
        'openai/gpt-6-sol-pro:batch' => ['OpenAI: GPT-6 Sol Pro (batch)', Api::OpenAiCompletions, 1_050_000, 128_000, true, true, 1.0, 5.0, 0.1, 1.25, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'tiers' => [[272_000, 2.0, 7.5, 0.2, 2.5]]],
        'openai/gpt-6-sol:batch' => ['OpenAI: GPT-6 Sol (batch)', Api::OpenAiCompletions, 1_050_000, 128_000, true, true, 1.0, 5.0, 0.1, 1.25, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'tiers' => [[272_000, 2.0, 7.5, 0.2, 2.5]]],
        'openai/gpt-6.1-sol' => ['OpenAI: GPT-6.1 Sol', Api::OpenAiCompletions, 1_050_000, 128_000, true, true, 2.0, 10.0, 0.1, 2.5, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'tiers' => [[272_000, 4.0, 15.0, 0.2, 5.0]]],
        'openai/gpt-6.1-sol-pro' => ['OpenAI: GPT-6.1 Sol Pro', Api::OpenAiCompletions, 1_050_000, 128_000, true, true, 2.0, 10.0, 0.1, 2.5, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'tiers' => [[272_000, 4.0, 15.0, 0.2, 5.0]]],
        'openai/gpt-6.1-sol-pro:batch' => ['OpenAI: GPT-6.1 Sol Pro (batch)', Api::OpenAiCompletions, 1_050_000, 128_000, true, true, 1.0, 5.0, 0.05, 1.25, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'tiers' => [[272_000, 2.0, 7.5, 0.1, 2.5]]],
        'openai/gpt-6.1-sol:batch' => ['OpenAI: GPT-6.1 Sol (batch)', Api::OpenAiCompletions, 1_050_000, 128_000, true, true, 1.0, 5.0, 0.05, 1.25, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'tiers' => [[272_000, 2.0, 7.5, 0.1, 2.5]]],
        'openai/gpt-6.1-terra' => ['OpenAI: GPT-6.1 Terra', Api::OpenAiCompletions, 1_050_000, 128_000, true, true, 1.0, 5.0, 0.05, 1.25, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'tiers' => [[272_000, 2.0, 7.5, 0.1, 2.5]]],
        'openai/gpt-6.1-terra-pro' => ['OpenAI: GPT-6.1 Terra Pro', Api::OpenAiCompletions, 1_050_000, 128_000, true, true, 1.0, 5.0, 0.05, 1.25, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'tiers' => [[272_000, 2.0, 7.5, 0.1, 2.5]]],
        'openai/gpt-6.1-terra-pro:batch' => ['OpenAI: GPT-6.1 Terra Pro (batch)', Api::OpenAiCompletions, 1_050_000, 128_000, true, true, 0.5, 2.5, 0.025, 0.625, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'tiers' => [[272_000, 1.0, 3.75, 0.05, 1.25]]],
        'openai/gpt-6.1-terra:batch' => ['OpenAI: GPT-6.1 Terra (batch)', Api::OpenAiCompletions, 1_050_000, 128_000, true, true, 0.5, 2.5, 0.025, 0.625, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'tiers' => [[272_000, 1.0, 3.75, 0.05, 1.25]]],
        'openai/gpt-6.2-astra' => ['OpenAI: GPT-6.2 Astra', Api::OpenAiCompletions, 1_050_000, 128_000, true, true, 8.0, 40.0, 0.4, 10.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'tiers' => [[272_000, 16.0, 60.0, 0.8, 20.0]]],
        'openai/gpt-6.2-astra-pro' => ['OpenAI: GPT-6.2 Astra Pro', Api::OpenAiCompletions, 1_050_000, 128_000, true, true, 8.0, 40.0, 0.4, 10.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'tiers' => [[272_000, 16.0, 60.0, 0.8, 20.0]]],
        'openai/gpt-6.2-astra-pro:batch' => ['OpenAI: GPT-6.2 Astra Pro (batch)', Api::OpenAiCompletions, 1_050_000, 128_000, true, true, 4.0, 20.0, 0.2, 5.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'tiers' => [[272_000, 8.0, 30.0, 0.4, 10.0]]],
        'openai/gpt-6.2-astra:batch' => ['OpenAI: GPT-6.2 Astra (batch)', Api::OpenAiCompletions, 1_050_000, 128_000, true, true, 4.0, 20.0, 0.2, 5.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'tiers' => [[272_000, 8.0, 30.0, 0.4, 10.0]]],
        'openai/gpt-6.2-sol' => ['OpenAI: GPT-6.2 Sol', Api::OpenAiCompletions, 1_050_000, 128_000, true, true, 2.0, 10.0, 0.1, 2.5, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'tiers' => [[272_000, 4.0, 15.0, 0.2, 5.0]]],
        'openai/gpt-6.2-sol-pro' => ['OpenAI: GPT-6.2 Sol Pro', Api::OpenAiCompletions, 1_050_000, 128_000, true, true, 2.0, 10.0, 0.1, 2.5, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'tiers' => [[272_000, 4.0, 15.0, 0.2, 5.0]]],
        'openai/gpt-6.2-sol-pro:batch' => ['OpenAI: GPT-6.2 Sol Pro (batch)', Api::OpenAiCompletions, 1_050_000, 128_000, true, true, 1.0, 5.0, 0.05, 1.25, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'tiers' => [[272_000, 2.0, 7.5, 0.1, 2.5]]],
        'openai/gpt-6.2-sol:batch' => ['OpenAI: GPT-6.2 Sol (batch)', Api::OpenAiCompletions, 1_050_000, 128_000, true, true, 1.0, 5.0, 0.05, 1.25, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'tiers' => [[272_000, 2.0, 7.5, 0.1, 2.5]]],
        'openai/gpt-6.3-astra' => ['OpenAI: GPT-6.3 Astra', Api::OpenAiCompletions, 1_050_000, 128_000, true, true, 8.0, 40.0, 0.4, 10.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'tiers' => [[272_000, 16.0, 60.0, 0.8, 20.0]]],
        'openai/gpt-6.3-astra:batch' => ['OpenAI: GPT-6.3 Astra (batch)', Api::OpenAiCompletions, 1_050_000, 128_000, true, true, 4.0, 20.0, 0.2, 5.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'tiers' => [[272_000, 8.0, 30.0, 0.4, 10.0]]],
        'openai/gpt-audio' => ['OpenAI: GPT Audio', Api::OpenAiCompletions, 128_000, 16_384, false, false, 2.5, 10.0, 0.0, 0.0],
        'openai/gpt-audio-mini' => ['OpenAI: GPT Audio Mini', Api::OpenAiCompletions, 128_000, 16_384, false, false, 0.6, 2.4, 0.0, 0.0],
        'openai/gpt-chat-latest' => ['OpenAI: GPT Chat Latest', Api::OpenAiCompletions, 400_000, 128_000, false, true, 5.0, 30.0, 0.5, 0.0],
        'openai/gpt-oss-120b' => ['OpenAI: gpt-oss-120b', Api::OpenAiCompletions, 131_072, 117_964, true, false, 0.09, 0.36, 0.0, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'openai/gpt-oss-120b:batch' => ['OpenAI: gpt-oss-120b (batch)', Api::OpenAiCompletions, 131_072, 117_964, true, false, 0.0296, 0.136, 0.0148, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'openai/gpt-oss-120b:tee' => ['OpenAI: gpt-oss-120b (TEE)', Api::OpenAiCompletions, 131_072, 65_536, true, false, 0.12, 0.5, 0.042, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'openai/gpt-oss-20b' => ['OpenAI: gpt-oss-20b', Api::OpenAiCompletions, 131_072, 117_964, true, false, 0.03, 0.13, 0.03, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'openai/gpt-oss-20b:batch' => ['OpenAI: gpt-oss-20b (batch)', Api::OpenAiCompletions, 131_072, 117_964, true, false, 0.024, 0.112, 0.012, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'openai/gpt-oss-safeguard-20b' => ['OpenAI: gpt-oss-safeguard-20b', Api::OpenAiCompletions, 131_072, 117_964, true, false, 0.07, 0.2, 0.0, 0.0, 'thinkingLevelMap' => ['off' => null]],
        'openrouter/auto' => ['Auto Router', Api::OpenAiCompletions, 2_000_000, 65_536, true, true, 0.0, 0.0, 0.0, 0.0],
        'openrouter/auto-beta' => ['Auto Router (Beta)', Api::OpenAiCompletions, 2_000_000, 65_536, true, true, 0.0, 0.0, 0.0, 0.0],
        'openrouter/auto-code' => ['Auto Code', Api::OpenAiCompletions, 2_000_000, 65_536, true, true, 0.0, 0.0, 0.0, 0.0],
        'openrouter/free' => ['Free Models Router', Api::OpenAiCompletions, 200_000, 4_096, true, true, 0.0, 0.0, 0.0, 0.0],
        'openrouter/fusion' => ['OpenRouter: Fusion', Api::OpenAiCompletions, 1_000_000, 30_000, true, false, 0.0, 0.0, 0.0, 0.0],
        'openrouter/pareto-code' => ['Pareto Code Router', Api::OpenAiCompletions, 2_000_000, 4_096, true, false, 0.0, 0.0, 0.0, 0.0],
        'particle-ai/particle-1' => ['Particle AI: Particle-1', Api::OpenAiCompletions, 1_048_576, 943_718, true, true, 0.07, 0.5, 0.03, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'particle-ai/particle-1:free' => ['Particle AI: Particle-1 (free)', Api::OpenAiCompletions, 1_048_576, 943_718, true, true, 0.0, 0.0, 0.0, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'perceptron/perceptron-mk1.5' => ['Perceptron: Perceptron Mk1.5', Api::OpenAiCompletions, 36_864, 8_192, true, true, 0.15, 1.5, 0.0, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'prime-intellect/intellect-4' => ['Prime Intellect: INTELLECT-4', Api::OpenAiCompletions, 1_048_576, 131_072, true, false, 0.1, 0.4, 0.01, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'prime-intellect/intellect-4:free' => ['Prime Intellect: INTELLECT-4 (free)', Api::OpenAiCompletions, 1_048_576, 131_072, true, false, 0.0, 0.0, 0.0, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'prism-ml/ternary-bonsai-2-27b' => ['PrismML: Ternary Bonsai 2 27B', Api::OpenAiCompletions, 262_144, 32_768, true, true, 0.075, 0.5, 0.0375, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => null, 'medium' => 'medium', 'high' => null, 'xhigh' => 'xhigh', 'max' => null]],
        'prism-ml/ternary-bonsai-2-9b' => ['PrismML: Ternary Bonsai 2 9B', Api::OpenAiCompletions, 262_144, 65_536, true, true, 0.08, 0.13, 0.04, 0.0],
        'qwen/qwen-2.5-72b-instruct' => ['Qwen2.5 72B Instruct', Api::OpenAiCompletions, 32_768, 16_384, false, false, 0.36, 0.4, 0.0, 0.0],
        'qwen/qwen-plus' => ['Qwen: Qwen-Plus', Api::OpenAiCompletions, 1_000_000, 32_768, false, false, 0.26, 0.78, 0.052, 0.325, 'tiers' => [[256_000, 0.78, 2.34, 0.156, 0.975]]],
        'qwen/qwen3-14b' => ['Qwen: Qwen3 14B', Api::OpenAiCompletions, 40_960, 16_384, true, false, 0.12, 0.24, 0.0, 0.0],
        'qwen/qwen3-235b-a22b-2507' => ['Qwen: Qwen3 235B A22B Instruct 2507', Api::OpenAiCompletions, 262_144, 16_384, false, false, 0.09, 0.55, 0.0, 0.0],
        'qwen/qwen3-30b-a3b' => ['Qwen: Qwen3 30B A3B', Api::OpenAiCompletions, 40_960, 16_384, true, false, 0.12, 0.5, 0.0, 0.0],
        'qwen/qwen3-30b-a3b-instruct-2507' => ['Qwen: Qwen3 30B A3B Instruct 2507', Api::OpenAiCompletions, 262_144, 65_536, false, false, 0.1, 0.32, 0.05, 0.0],
        'qwen/qwen3-30b-a3b-instruct-2507:tee' => ['Qwen: Qwen3 30B A3B Instruct 2507 (TEE)', Api::OpenAiCompletions, 262_144, 65_536, false, false, 0.1, 0.32, 0.05, 0.0],
        'qwen/qwen3-32b' => ['Qwen: Qwen3 32B', Api::OpenAiCompletions, 40_960, 16_384, true, false, 0.08, 0.28, 0.0, 0.0],
        'qwen/qwen3-coder' => ['Qwen: Qwen3 Coder 480B A35B', Api::OpenAiCompletions, 262_144, 65_536, false, false, 0.3, 1.0, 0.1, 0.0],
        'qwen/qwen3-coder-30b-a3b-instruct' => ['Qwen: Qwen3 Coder 30B A3B Instruct', Api::OpenAiCompletions, 262_144, 235_929, false, false, 0.07, 0.28, 0.0, 0.0],
        'qwen/qwen3-coder-flash' => ['Qwen: Qwen3 Coder Flash', Api::OpenAiCompletions, 1_000_000, 65_536, false, false, 0.195, 0.975, 0.039, 0.24375, 'tiers' => [[32_000, 0.325, 1.625, 0.065, 0.40625], [128_000, 0.52, 2.6, 0.104, 0.65]]],
        'qwen/qwen3-coder-next' => ['Qwen: Qwen3 Coder Next', Api::OpenAiCompletions, 262_144, 235_929, false, false, 0.12, 0.8, 0.07, 0.0],
        'qwen/qwen3-coder-next:tee' => ['Qwen: Qwen3 Coder Next (TEE)', Api::OpenAiCompletions, 262_144, 65_536, false, false, 0.11, 0.8, 0.0495, 0.0],
        'qwen/qwen3-next-80b-a3b-instruct' => ['Qwen: Qwen3 Next 80B A3B Instruct', Api::OpenAiCompletions, 262_144, 16_384, false, false, 0.09, 1.1, 0.0, 0.0],
        'qwen/qwen3-vl-235b-a22b-instruct' => ['Qwen: Qwen3 VL 235B A22B Instruct', Api::OpenAiCompletions, 262_144, 235_929, false, true, 0.21, 1.9, 0.1, 0.0],
        'qwen/qwen3-vl-30b-a3b-instruct' => ['Qwen: Qwen3 VL 30B A3B Instruct', Api::OpenAiCompletions, 262_144, 16_384, false, true, 0.15, 0.6, 0.0, 0.0],
        'qwen/qwen3-vl-30b-a3b-instruct:tee' => ['Qwen: Qwen3 VL 30B A3B Instruct (TEE)', Api::OpenAiCompletions, 262_144, 16_384, false, true, 0.17, 0.65, 0.085, 0.0],
        'qwen/qwen3-vl-8b-instruct' => ['Qwen: Qwen3 VL 8B Instruct', Api::OpenAiCompletions, 262_144, 235_929, false, true, 0.25, 0.75, 0.12, 0.0],
        'qwen/qwen3.5-122b-a10b' => ['Qwen: Qwen3.5-122B-A10B', Api::OpenAiCompletions, 262_144, 65_536, true, true, 0.26, 2.08, 0.0, 0.0],
        'qwen/qwen3.5-27b' => ['Qwen: Qwen3.5-27B', Api::OpenAiCompletions, 262_144, 65_536, true, true, 0.195, 1.56, 0.0, 0.0],
        'qwen/qwen3.5-27b:tee' => ['Qwen: Qwen3.5-27B (TEE)', Api::OpenAiCompletions, 262_144, 235_929, true, true, 0.225, 1.88, 0.05625, 0.0],
        'qwen/qwen3.5-35b-a3b' => ['Qwen: Qwen3.5-35B-A3B', Api::OpenAiCompletions, 262_144, 81_920, true, true, 0.14, 1.0, 0.05, 0.0],
        'qwen/qwen3.5-397b-a17b' => ['Qwen: Qwen3.5 397B A17B', Api::OpenAiCompletions, 262_144, 235_929, true, true, 0.5, 3.6, 0.3, 0.0],
        'qwen/qwen3.5-9b' => ['Qwen: Qwen3.5-9B', Api::OpenAiCompletions, 262_144, 40_960, true, true, 0.085, 0.125, 0.0765, 0.0],
        'qwen/qwen3.5-flash-02-23' => ['Qwen: Qwen3.5-Flash', Api::OpenAiCompletions, 1_000_000, 65_536, true, true, 0.065, 0.26, 0.0, 0.0],
        'qwen/qwen3.5-plus-02-15' => ['Qwen: Qwen3.5 Plus 2026-02-15', Api::OpenAiCompletions, 1_000_000, 65_536, true, true, 0.26, 1.56, 0.0, 0.0, 'tiers' => [[256_000, 0.325, 1.95, 0.0, 0.0]]],
        'qwen/qwen3.5-plus-20260420' => ['Qwen: Qwen3.5 Plus 2026-04-20', Api::OpenAiCompletions, 1_000_000, 65_536, true, true, 0.3, 1.8, 0.03, 0.375, 'tiers' => [[256_000, 0.375, 2.25, 0.0375, 0.46875]]],
        'qwen/qwen3.6-27b' => ['Qwen: Qwen3.6 27B', Api::OpenAiCompletions, 262_144, 81_920, true, true, 0.32, 3.2, 0.0, 0.0],
        'qwen/qwen3.6-27b:tee' => ['Qwen: Qwen3.6 27B (TEE)', Api::OpenAiCompletions, 262_144, 65_536, true, true, 0.31, 3.04, 0.1178, 0.0],
        'qwen/qwen3.6-35b-a3b' => ['Qwen: Qwen3.6 35B A3B', Api::OpenAiCompletions, 262_144, 65_536, true, true, 0.12, 0.9, 0.108, 0.0],
        'qwen/qwen3.6-flash' => ['Qwen: Qwen3.6 Flash', Api::OpenAiCompletions, 1_000_000, 65_536, true, true, 0.1875, 1.125, 0.01875, 0.234375, 'tiers' => [[256_000, 0.75, 3.0, 0.075, 0.9375]]],
        'qwen/qwen3.6-plus' => ['Qwen: Qwen3.6 Plus', Api::OpenAiCompletions, 1_000_000, 65_536, true, true, 0.325, 1.95, 0.0325, 0.40625, 'tiers' => [[256_000, 1.3, 3.9, 0.13, 1.625]]],
        'qwen/qwen3.7-flash' => ['Qwen: Qwen3.7 Flash', Api::OpenAiCompletions, 1_000_000, 131_072, true, true, 0.03, 0.13, 0.006, 0.038, 'tiers' => [[32_000, 0.1, 0.4, 0.02, 0.125], [256_000, 0.2, 0.8, 0.04, 0.25]]],
        'qwen/qwen3.7-max' => ['Qwen: Qwen3.7 Max', Api::OpenAiCompletions, 1_000_000, 131_072, true, false, 1.475, 4.425, 0.295, 1.84375],
        'qwen/qwen3.7-plus' => ['Qwen: Qwen3.7 Plus', Api::OpenAiCompletions, 1_000_000, 131_072, true, true, 0.32, 1.28, 0.064, 0.4, 'tiers' => [[256_000, 0.96, 3.84, 0.192, 1.2]]],
        'qwen/qwen3.7-plus:batch' => ['Qwen: Qwen3.7 Plus (batch)', Api::OpenAiCompletions, 262_144, 131_072, true, true, 0.23, 0.92, 0.0, 0.0],
        'qwen/qwen3.8-2.4t-a95b' => ['Qwen: Qwen3.8 2.4T A95B', Api::OpenAiCompletions, 1_000_000, 900_000, true, false, 2.0, 6.0, 0.25, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => null, 'xhigh' => 'xhigh', 'max' => null]],
        'qwen/qwen3.8-27b' => ['Qwen: Qwen3.8 27B', Api::OpenAiCompletions, 262_144, 235_929, true, true, 0.06, 1.96, 0.059, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => null, 'xhigh' => 'xhigh', 'max' => null]],
        'qwen/qwen3.8-27b:batch' => ['Qwen: Qwen3.8 27B (batch)', Api::OpenAiCompletions, 262_144, 235_929, true, true, 0.12, 1.5, 0.03, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => null, 'xhigh' => 'xhigh', 'max' => null]],
        'qwen/qwen3.8-27b:tee' => ['Qwen: Qwen3.8 27B (TEE)', Api::OpenAiCompletions, 262_144, 235_929, true, true, 0.04, 1.25, 0.01632, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => null, 'xhigh' => 'xhigh', 'max' => null]],
        'qwen/qwen3.8-flash' => ['Qwen: Qwen3.8 Flash', Api::OpenAiCompletions, 1_000_000, 131_072, true, true, 0.15, 0.47, 0.016, 0.2],
        'qwen/qwen3.8-max-0902' => ['Qwen: Qwen3.8 Max (0902)', Api::OpenAiCompletions, 1_000_000, 131_072, true, true, 2.0, 6.0, 0.25, 2.5, 'thinkingLevelMap' => ['off' => null, 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'qwen/qwen3.8-max-0902:batch' => ['Qwen: Qwen3.8 Max (0902) (batch)', Api::OpenAiCompletions, 262_144, 131_072, true, true, 1.15, 3.45, 0.0, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'qwen/qwen3.8-max-prime' => ['Qwen: Qwen3.8 Max Prime', Api::OpenAiCompletions, 1_000_000, 131_072, true, true, 4.0, 12.0, 0.5, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'qwen/qwen3.8-omni-flash' => ['Qwen: Qwen3.8 Omni Flash', Api::OpenAiCompletions, 1_000_000, 131_072, true, true, 0.15, 0.47, 0.016, 0.0],
        'qwen/qwen4-35b-a3b' => ['Qwen: Qwen4 35B A3B', Api::OpenAiCompletions, 500_000, 65_536, true, true, 0.02, 0.15, 0.0, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'qwen/qwen4-35b-a3b:batch' => ['Qwen: Qwen4 35B A3B (batch)', Api::OpenAiCompletions, 1_048_576, 131_072, true, true, 0.03, 0.18, 0.002, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'qwen/qwen4-35b-a3b:tee' => ['Qwen: Qwen4 35B A3B (TEE)', Api::OpenAiCompletions, 262_144, 235_929, true, true, 0.029, 0.175, 0.00145, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'qwen/qwen4-max' => ['Qwen: Qwen4 Max', Api::OpenAiCompletions, 1_000_000, 131_072, true, true, 1.425, 4.275, 0.07125, 1.78125, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'radixark/daisyrose-27b' => ['RadixArk: DaisyRose 27B', Api::OpenAiCompletions, 262_144, 235_929, true, true, 0.2, 2.5, 0.05, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => null, 'xhigh' => 'xhigh', 'max' => null]],
        'recursive/flint-v1.1:free' => ['Recursive: Flint 1.1 (free)', Api::OpenAiCompletions, 262_144, 235_929, true, false, 0.0, 0.0, 0.0, 0.0, 'thinkingLevelMap' => ['off' => null]],
        'reflection/beam-1.0-501b-a23b' => ['Reflection: Beam 1.0 501B A23B', Api::OpenAiCompletions, 1_048_576, 943_718, true, false, 0.26, 1.0, 0.04, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'rekaai/reka-edge' => ['Reka Edge', Api::OpenAiCompletions, 16_384, 14_745, false, true, 0.1, 0.1, 0.0, 0.0],
        'relace/relace-search' => ['Relace: Relace Search', Api::OpenAiCompletions, 256_000, 128_000, false, false, 1.0, 3.0, 0.0, 0.0],
        'sakana/fugu-max' => ['Sakana: Fugu Max', Api::OpenAiCompletions, 1_000_000, 128_000, true, true, 2.0, 6.0, 0.25, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => null, 'medium' => null, 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'sakana/fugu-ultra' => ['Sakana: Fugu Ultra', Api::OpenAiCompletions, 1_000_000, 128_000, true, true, 5.0, 30.0, 0.5, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => null, 'medium' => null, 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'tiers' => [[272_000, 10.0, 45.0, 1.0, 0.0]]],
        'sakana/fugu-ultra-v2' => ['Sakana: Fugu Ultra v2', Api::OpenAiCompletions, 1_000_000, 128_000, true, true, 5.0, 30.0, 0.5, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => null, 'medium' => null, 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'tiers' => [[272_000, 10.0, 45.0, 1.0, 0.0]]],
        'sakana/sakana-namazu' => ['Sakana: Sakana Namazu', Api::OpenAiCompletions, 262_144, 65_536, true, true, 1.9, 6.0, 0.3, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => null, 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'scaledown/toolcall-fast' => ['ScaleDown: Toolcall Fast', Api::OpenAiCompletions, 100_000, 90_000, false, false, 0.04, 0.0, 0.0, 0.0],
        'scaledown/toolcall:free' => ['ScaleDown: Toolcall (free)', Api::OpenAiCompletions, 1_000_000, 900_000, false, false, 0.0, 0.0, 0.0, 0.0],
        'stepfun/step-3.7-flash' => ['StepFun: Step 3.7 Flash', Api::OpenAiCompletions, 256_000, 230_400, true, true, 0.2, 1.15, 0.04, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'stepfun/step-5' => ['StepFun: Step 5', Api::OpenAiCompletions, 1_048_576, 943_718, true, true, 1.0, 2.7, 0.1, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'subquadratic/subq-savant-1.5' => ['Subquadratic: SubQ Savant 1.5', Api::OpenAiCompletions, 4_194_304, 32_768, true, true, 0.05, 0.25, 0.005, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'tencent/hy4' => ['Tencent: Hy4', Api::OpenAiCompletions, 1_048_576, 65_536, true, true, 0.417, 1.2505, 0.021, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'tencent/hy4-flash' => ['Tencent: Hy4 flash', Api::OpenAiCompletions, 1_048_576, 943_718, true, true, 0.05, 0.2, 0.003, 0.0],
        'tencent/hy4.1-flash' => ['Tencent: Hy4.1 flash', Api::OpenAiCompletions, 1_048_576, 65_536, true, true, 0.035, 0.1405, 0.0015, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => null, 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'tencent/hy4.1-flash:tee' => ['Tencent: Hy4.1 flash (TEE)', Api::OpenAiCompletions, 1_048_576, 65_536, true, true, 0.6, 2.4, 0.06, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => null, 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'thinkingmachines/inkling' => ['Thinking Machines: Inkling', Api::OpenAiCompletions, 1_048_576, 262_144, true, true, 1.2, 5.0, 0.27, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'thinkingmachines/inkling-2-mini' => ['Thinking Machines: Inkling 2 Mini', Api::OpenAiCompletions, 1_048_576, 65_536, true, true, 0.02475, 0.099, 0.01176, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'thinkingmachines/inkling-2-mini:tee' => ['Thinking Machines: Inkling 2 Mini (TEE)', Api::OpenAiCompletions, 262_144, 65_536, true, true, 0.06, 0.24, 0.02838, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'thinkingmachines/inkling-2-small' => ['Thinking Machines: Inkling 2 Small', Api::OpenAiCompletions, 262_144, 40_960, true, true, 0.19, 1.5, 0.0, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'thinkingmachines/inkling-2-small:tee' => ['Thinking Machines: Inkling 2 Small (TEE)', Api::OpenAiCompletions, 524_288, 471_859, true, true, 0.3, 1.0, 0.03, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'thinkingmachines/inkling-small:batch' => ['Thinking Machines: Inkling Small (batch)', Api::OpenAiCompletions, 524_288, 262_144, true, true, 0.36, 0.96, 0.08, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'typesafe/jev-router' => ['TypeSafe: Jev Router', Api::OpenAiCompletions, 1_000_000, 65_536, true, true, 0.0, 0.0, 0.0, 0.0],
        'upstage/solar-mini-4-5' => ['Upstage: Solar Mini 4.5', Api::OpenAiCompletions, 524_288, 131_072, true, false, 0.03, 0.12, 0.003, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'upstage/solar-pro-4-contributor' => ['Upstage: Solar Pro 4 Contributor', Api::OpenAiCompletions, 524_288, 131_072, true, false, 0.09, 0.36, 0.018, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'upstage/solar-pro4' => ['Upstage: Solar Pro 4', Api::OpenAiCompletions, 524_288, 131_072, true, false, 0.15, 0.6, 0.03, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'x-ai/grok-4.20' => ['SpaceXSI: Grok 4.20', Api::OpenAiCompletions, 2_000_000, 1_800_000, true, true, 1.25, 2.5, 0.2, 0.0, 'tiers' => [[200_000, 2.5, 5.0, 0.4, 0.0]]],
        'x-ai/grok-4.3' => ['SpaceXSI: Grok 4.3', Api::OpenAiCompletions, 1_000_000, 900_000, true, true, 1.25, 2.5, 0.2, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null], 'tiers' => [[200_000, 2.5, 5.0, 0.4, 0.0]]],
        'x-ai/grok-4.3:batch' => ['SpaceXSI: Grok 4.3 (batch)', Api::OpenAiCompletions, 1_000_000, 900_000, true, true, 1.0, 2.0, 0.16, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null], 'tiers' => [[200_000, 2.0, 4.0, 0.32, 0.0]]],
        'x-ai/grok-4.5' => ['SpaceXSI: Grok 4.5', Api::OpenAiCompletions, 500_000, 450_000, true, true, 2.0, 6.0, 0.3, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null], 'tiers' => [[200_000, 4.0, 12.0, 0.6, 0.0]]],
        'x-ai/grok-4.6' => ['SpaceXSI: Grok 4.6', Api::OpenAiCompletions, 500_000, 450_000, true, true, 2.0, 6.0, 0.5, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null], 'tiers' => [[200_000, 4.0, 12.0, 1.0, 0.0]]],
        'x-ai/grok-4.6:batch' => ['SpaceXSI: Grok 4.6 (batch)', Api::OpenAiCompletions, 500_000, 450_000, true, true, 1.6, 4.8, 0.4, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null], 'tiers' => [[200_000, 3.2, 9.6, 0.8, 0.0]]],
        'x-ai/grok-4.7' => ['SpaceXSI: Grok 4.7', Api::OpenAiCompletions, 500_000, 450_000, true, true, 2.0, 6.0, 0.5, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null], 'tiers' => [[200_000, 4.0, 12.0, 1.0, 0.0]]],
        'x-ai/grok-4.7:batch' => ['SpaceXSI: Grok 4.7 (batch)', Api::OpenAiCompletions, 500_000, 450_000, true, true, 1.6, 4.8, 0.4, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null], 'tiers' => [[200_000, 3.2, 9.6, 0.8, 0.0]]],
        'xiaomi/mimo-v2.6-flash' => ['Xiaomi: MiMo-V2.6-Flash', Api::OpenAiCompletions, 1_048_576, 131_072, true, true, 0.14, 0.28, 0.0028, 0.0],
        'xiaomi/mimo-v2.6-flash-mopd' => ['Xiaomi: MiMo-V2.6-Flash-MOPD', Api::OpenAiCompletions, 1_048_576, 32_768, true, true, 0.5, 1.0, 0.05, 0.0],
        'xiaomi/mimo-v2.6-pro' => ['Xiaomi: MiMo-V2.6-Pro', Api::OpenAiCompletions, 1_048_576, 131_072, true, true, 0.435, 0.87, 0.0036, 0.0],
        'xiaomi/mimo-v2.6-pro-ultraspeed' => ['Xiaomi: MiMo-V2.6-Pro-UltraSpeed', Api::OpenAiCompletions, 1_048_576, 131_072, true, true, 4.35, 8.7, 0.036, 0.0],
        'z-ai/glm-4.5-air' => ['Z.ai: GLM 4.5 Air', Api::OpenAiCompletions, 131_072, 98_304, true, false, 0.2, 1.1, 0.03, 0.0],
        'z-ai/glm-4.6' => ['Z.ai: GLM 4.6', Api::OpenAiCompletions, 202_752, 131_072, true, false, 0.5, 2.0, 0.1, 0.0],
        'z-ai/glm-4.6v' => ['Z.ai: GLM 4.6V', Api::OpenAiCompletions, 131_072, 32_768, true, true, 0.3, 0.9, 0.05, 0.0],
        'z-ai/glm-4.7' => ['Z.ai: GLM 4.7', Api::OpenAiCompletions, 202_752, 131_072, true, false, 0.4, 1.75, 0.08, 0.0],
        'z-ai/glm-4.7-flash' => ['Z.ai: GLM 4.7 Flash', Api::OpenAiCompletions, 131_072, 117_964, true, false, 0.0605, 0.4, 0.0, 0.0],
        'z-ai/glm-5' => ['Z.ai: GLM 5', Api::OpenAiCompletions, 198_000, 128_000, true, false, 0.6, 1.9, 0.119, 0.0],
        'z-ai/glm-5.1' => ['Z.ai: GLM 5.1', Api::OpenAiCompletions, 202_752, 65_535, true, false, 1.95, 6.2, 0.312, 0.0],
        'z-ai/glm-5.1:tee' => ['Z.ai: GLM 5.1 (TEE)', Api::OpenAiCompletions, 202_752, 65_535, true, false, 1.95, 6.2, 0.312, 0.0],
        'z-ai/glm-5.2' => ['Z.ai: GLM 5.2', Api::OpenAiCompletions, 1_048_576, 943_718, true, false, 0.065, 5.2, 0.055, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => null, 'medium' => null, 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'z-ai/glm-5.3' => ['Z.ai: GLM 5.3', Api::OpenAiCompletions, 1_048_576, 943_718, true, false, 0.0774, 1.554, 0.0765, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'z-ai/glm-5.3-flash' => ['Z.ai: GLM 5.3 Flash', Api::OpenAiCompletions, 1_048_576, 943_718, true, true, 0.075, 0.25, 0.015, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'z-ai/glm-5.3-flash:batch' => ['Z.ai: GLM 5.3 Flash (batch)', Api::OpenAiCompletions, 1_048_575, 943_717, true, true, 0.023, 0.068, 0.009, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'z-ai/glm-5.3-flash:tee' => ['Z.ai: GLM 5.3 Flash (TEE)', Api::OpenAiCompletions, 1_048_576, 943_718, true, true, 0.08, 0.5, 0.012, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'z-ai/glm-5.3-flashx' => ['Z.ai: GLM 5.3 FlashX', Api::OpenAiCompletions, 1_048_576, 131_072, true, true, 0.37, 1.25, 0.075, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'z-ai/glm-5.3-flashx-legal' => ['Z.ai: GLM 5.3 FlashX Legal', Api::OpenAiCompletions, 1_048_576, 131_072, true, true, 0.37, 1.25, 0.075, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'z-ai/glm-5.3-prime' => ['Z.ai: GLM 5.3 Prime', Api::OpenAiCompletions, 1_000_000, 131_072, true, false, 1.68, 5.28, 0.336, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'z-ai/glm-5.3:batch' => ['Z.ai: GLM 5.3 (batch)', Api::OpenAiCompletions, 1_048_575, 943_717, true, false, 0.28, 1.249, 0.061, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'z-ai/glm-5.3:free' => ['Z.ai: GLM 5.3 (free)', Api::OpenAiCompletions, 1_048_576, 943_718, true, false, 0.0, 0.0, 0.0, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'z-ai/glm-5.3:tee' => ['Z.ai: GLM 5.3 (TEE)', Api::OpenAiCompletions, 1_048_576, 943_718, true, false, 1.8, 5.75, 0.45, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'z-ai/glm-5.4' => ['Z.ai: GLM 5.4', Api::OpenAiCompletions, 1_048_576, 943_718, true, true, 1.4, 4.4, 0.26, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'z-ai/glm-5.4:tee' => ['Z.ai: GLM 5.4 (TEE)', Api::OpenAiCompletions, 262_144, 131_072, true, true, 1.4, 4.4, 0.25998, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'z-ai/glm-5v-turbo' => ['Z.ai: GLM 5V Turbo', Api::OpenAiCompletions, 202_752, 131_072, true, true, 1.2, 4.0, 0.24, 0.0],
        '~anthropic/claude-fable-latest' => ['Anthropic: Claude Fable Latest', Api::AnthropicMessages, 1_000_000, 128_000, true, true, 8.0, 40.0, 0.2, 10.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        '~anthropic/claude-haiku-latest' => ['Anthropic: Claude Haiku Latest', Api::AnthropicMessages, 1_000_000, 128_000, true, true, 0.1, 0.5, 0.01, 0.125, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'tiers' => [[100_000, 0.5, 2.5, 0.05, 0.625]]],
        '~anthropic/claude-opus-latest' => ['Anthropic: Claude Opus Latest', Api::AnthropicMessages, 1_000_000, 128_000, true, true, 4.0, 20.0, 0.2, 5.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        '~anthropic/claude-sonnet-latest' => ['Anthropic: Claude Sonnet Latest', Api::AnthropicMessages, 1_000_000, 128_000, true, true, 2.0, 10.0, 0.1, 2.5, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        '~deepseek/deepseek-flash-latest' => ['DeepSeek: DeepSeek Flash Latest', Api::OpenAiCompletions, 1_048_576, 393_216, true, true, 0.15, 0.6, 0.003, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        '~deepseek/deepseek-flash-latest:tee' => ['DeepSeek: DeepSeek Flash Latest (TEE)', Api::OpenAiCompletions, 1_048_576, 65_536, true, true, 0.21, 1.1, 0.0021, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        '~deepseek/deepseek-pro-latest' => ['DeepSeek: DeepSeek Pro Latest', Api::OpenAiCompletions, 1_048_576, 393_216, true, false, 1.32, 3.96, 0.044, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        '~deepseek/deepseek-v4-flash-latest' => ['DeepSeek: DeepSeek V4 Flash Latest', Api::OpenAiCompletions, 1_048_576, 384_000, true, false, 0.06, 0.18, 0.015, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        '~google/gemini-carbon-latest' => ['Google: Gemini Carbon Latest', Api::OpenAiCompletions, 1_048_576, 943_718, true, true, 4.0, 20.0, 0.2, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        '~google/gemini-flash-latest' => ['Google: Gemini Flash Latest', Api::OpenAiCompletions, 1_048_576, 65_536, true, true, 1.5, 7.5, 0.075, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        '~google/gemini-helium-latest' => ['Google: Gemini Helium Latest', Api::OpenAiCompletions, 1_048_576, 65_536, true, true, 1.5, 7.5, 0.075, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        '~google/gemini-neon-latest' => ['Google: Gemini Neon Latest', Api::OpenAiCompletions, 1_048_576, 943_718, true, true, 3.0, 15.0, 0.15, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        '~google/gemini-pro-latest' => ['Google: Gemini Pro Latest', Api::OpenAiCompletions, 1_048_576, 943_718, true, true, 4.0, 20.0, 0.2, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
        '~moonshotai/kimi-latest' => ['MoonshotAI: Kimi Latest', Api::OpenAiCompletions, 1_048_576, 131_072, true, true, 0.192, 15.9, 0.182, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        '~moonshotai/kimi-pro-latest' => ['MoonshotAI: Kimi Pro Latest', Api::OpenAiCompletions, 1_048_576, 943_718, true, true, 0.3, 8.0, 0.15, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        '~moonshotai/kimi-pro-latest:tee' => ['MoonshotAI: Kimi Pro Latest (TEE)', Api::OpenAiCompletions, 1_048_576, 65_535, true, true, 2.7, 13.5, 0.27, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        '~openai/gpt-astra-latest' => ['OpenAI: GPT Astra Latest', Api::OpenAiCompletions, 1_050_000, 128_000, true, true, 8.0, 40.0, 0.4, 10.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'tiers' => [[272_000, 16.0, 60.0, 0.8, 20.0]]],
        '~openai/gpt-luna-latest' => ['OpenAI: GPT Luna Latest', Api::OpenAiCompletions, 1_050_000, 128_000, true, true, 0.1, 0.5, 0.01, 0.125, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'tiers' => [[272_000, 0.2, 0.75, 0.02, 0.25]]],
        '~openai/gpt-mini-latest' => ['OpenAI: GPT Mini Latest', Api::OpenAiCompletions, 400_000, 128_000, true, true, 0.75, 4.5, 0.075, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        '~openai/gpt-sol-latest' => ['OpenAI: GPT Sol Latest', Api::OpenAiCompletions, 1_050_000, 128_000, true, true, 2.0, 10.0, 0.1, 2.5, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'tiers' => [[272_000, 4.0, 15.0, 0.2, 5.0]]],
        '~openai/gpt-terra-latest' => ['OpenAI: GPT Terra Latest', Api::OpenAiCompletions, 1_050_000, 128_000, true, true, 1.0, 5.0, 0.05, 1.25, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'], 'tiers' => [[272_000, 2.0, 7.5, 0.1, 2.5]]],
        '~recursive/flint-latest:free' => ['Recursive: Flint Latest (free)', Api::OpenAiCompletions, 262_144, 235_929, true, false, 0.0, 0.0, 0.0, 0.0, 'thinkingLevelMap' => ['off' => null]],
        '~x-ai/grok-latest' => ['xAI: Grok Latest', Api::OpenAiCompletions, 500_000, 450_000, true, true, 2.0, 6.0, 0.5, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null], 'tiers' => [[200_000, 4.0, 12.0, 1.0, 0.0]]],
        '~z-ai/glm-flash-latest' => ['Z.ai: GLM Flash Latest', Api::OpenAiCompletions, 1_048_576, 943_718, true, true, 0.075, 0.25, 0.015, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        '~z-ai/glm-flash-latest:tee' => ['Z.ai: GLM Flash Latest (TEE)', Api::OpenAiCompletions, 1_048_576, 943_718, true, true, 0.08, 0.5, 0.012, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        '~z-ai/glm-latest' => ['Z.ai: GLM Latest', Api::OpenAiCompletions, 1_048_576, 943_718, true, true, 1.4, 4.4, 0.26, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        '~z-ai/glm-latest:free' => ['Z.ai: GLM Latest (free)', Api::OpenAiCompletions, 1_048_576, 943_718, true, false, 0.0, 0.0, 0.0, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        '~z-ai/glm-latest:tee' => ['Z.ai: GLM Latest (TEE)', Api::OpenAiCompletions, 262_144, 131_072, true, true, 1.4, 4.4, 0.25998, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        // <<< generated
    ];

    /**
     * Alibaba Cloud Model Studio's Token Plan, international, China and Individual: models.dev's
     * `alibaba-token-plan` and `alibaba-token-plan-cn` ("pi exposes them as qwen-token-plan[-cn] plus
     * the Individual catalog view"), the Individual plan narrowed to `QWEN_TOKEN_PLAN_INDIVIDUAL_MODEL_IDS`.
     *
     * @var array<string, array<int|string, mixed>>
     */
    private const array QWEN_TOKEN_PLAN_MODELS = [
        // >>> generated from models.dev — rewritten by scripts/generate-models.php
        'deepseek-v4-flash-0731' => ['DeepSeek V4 Flash 0731', 1_000_000, 384_000, true, false, 0.0, 0.0, 0.0, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'deepseek-v4-pro' => ['DeepSeek V4 Pro', 1_000_000, 384_000, true, false, 0.0, 0.0, 0.0, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => null, 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'deepseek-v4-pro-0813' => ['DeepSeek V4 Pro 0813', 1_000_000, 384_000, true, false, 0.0, 0.0, 0.0, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'deepseek-v4.1-flash' => ['DeepSeek V4.1 Flash', 1_000_000, 384_000, true, true, 0.0, 0.0, 0.0, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'deepseek-v4.1-flash-1017' => ['DeepSeek V4.1 Flash 1017', 1_000_000, 384_000, true, true, 0.0, 0.0, 0.0, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'deepseek-v4.1-flash-1214' => ['DeepSeek V4.1 Flash 1214', 1_000_000, 384_000, true, true, 0.0, 0.0, 0.0, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'glm-5.1' => ['GLM-5.1', 202_752, 128_000, true, false, 0.0, 0.0, 0.0, 0.0, 'thinkingLevelMap' => ['minimal' => null, 'low' => null, 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'glm-5.2' => ['GLM-5.2', 1_000_000, 131_072, true, false, 0.0, 0.0, 0.0, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => null, 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'glm-5.3' => ['GLM-5.3', 1_000_000, 131_072, true, false, 0.0, 0.0, 0.0, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'glm-5.4' => ['GLM-5.4', 1_048_576, 131_072, true, true, 0.0, 0.0, 0.0, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'kimi-k2.6' => ['Kimi K2.6', 262_144, 262_144, true, true, 0.0, 0.0, 0.0, 0.0],
        'kimi-k2.7-code' => ['Kimi K2.7 Code', 262_144, 16_384, true, true, 0.0, 0.0, 0.0, 0.0],
        'kimi-k3.1-pro' => ['Kimi K3.1 Pro', 1_048_576, 1_048_576, true, true, 0.0, 0.0, 0.0, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'qwen3.6-flash' => ['Qwen3.6 Flash', 1_000_000, 65_536, true, true, 0.0, 0.0, 0.0, 0.0],
        'qwen3.6-plus' => ['Qwen3.6 Plus', 1_000_000, 65_536, true, true, 0.0, 0.0, 0.0, 0.0],
        'qwen3.7-max' => ['Qwen3.7 Max', 1_000_000, 131_072, true, false, 0.0, 0.0, 0.0, 0.0],
        'qwen3.7-plus' => ['Qwen3.7 Plus', 1_000_000, 65_536, true, true, 0.0, 0.0, 0.0, 0.0],
        'qwen3.8-flash' => ['Qwen3.8 Flash', 1_000_000, 131_072, true, true, 0.0, 0.0, 0.0, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => null, 'xhigh' => 'xhigh', 'max' => null]],
        'qwen3.8-max' => ['Qwen3.8 Max', 1_000_000, 131_072, true, true, 0.0, 0.0, 0.0, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => null, 'xhigh' => 'xhigh', 'max' => null]],
        'qwen4-35b-a3b' => ['Qwen4 35B-A3B', 1_000_000, 262_144, true, true, 0.0, 0.0, 0.0, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'qwen4-max' => ['Qwen4 Max', 1_000_000, 262_144, true, true, 0.0, 0.0, 0.0, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        // <<< generated
    ];

    /** @var array<string, array<int|string, mixed>> */
    private const array QWEN_TOKEN_PLAN_CN_MODELS = [
        // >>> generated from models.dev — rewritten by scripts/generate-models.php
        'deepseek-v4-flash-0731' => ['DeepSeek V4 Flash 0731', 1_000_000, 384_000, true, false, 0.0, 0.0, 0.0, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'deepseek-v4-pro' => ['DeepSeek V4 Pro', 1_000_000, 384_000, true, false, 0.0, 0.0, 0.0, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => null, 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'deepseek-v4-pro-0813' => ['DeepSeek V4 Pro 0813', 1_000_000, 384_000, true, false, 0.0, 0.0, 0.0, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'deepseek-v4.1-flash' => ['DeepSeek V4.1 Flash', 1_000_000, 384_000, true, true, 0.0, 0.0, 0.0, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'deepseek-v4.1-flash-1017' => ['DeepSeek V4.1 Flash 1017', 1_000_000, 384_000, true, true, 0.0, 0.0, 0.0, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'deepseek-v4.1-flash-1214' => ['DeepSeek V4.1 Flash 1214', 1_000_000, 384_000, true, true, 0.0, 0.0, 0.0, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'glm-5.1' => ['GLM-5.1', 202_752, 128_000, true, false, 0.0, 0.0, 0.0, 0.0, 'thinkingLevelMap' => ['minimal' => null, 'low' => null, 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'glm-5.2' => ['GLM-5.2', 1_000_000, 131_072, true, false, 0.0, 0.0, 0.0, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => null, 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'glm-5.3' => ['GLM-5.3', 1_000_000, 131_072, true, false, 0.0, 0.0, 0.0, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'glm-5.4' => ['GLM-5.4', 1_048_576, 131_072, true, true, 0.0, 0.0, 0.0, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'kimi-k2.6' => ['Kimi K2.6', 262_144, 262_144, true, true, 0.0, 0.0, 0.0, 0.0],
        'kimi-k2.7-code' => ['Kimi K2.7 Code', 262_144, 16_384, true, true, 0.0, 0.0, 0.0, 0.0],
        'kimi-k3.1-pro' => ['Kimi K3.1 Pro', 1_048_576, 1_048_576, true, true, 0.0, 0.0, 0.0, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'qwen3.6-flash' => ['Qwen3.6 Flash', 1_000_000, 65_536, true, true, 0.0, 0.0, 0.0, 0.0],
        'qwen3.6-plus' => ['Qwen3.6 Plus', 1_000_000, 65_536, true, true, 0.0, 0.0, 0.0, 0.0],
        'qwen3.7-max' => ['Qwen3.7 Max', 1_000_000, 131_072, true, false, 0.0, 0.0, 0.0, 0.0],
        'qwen3.7-plus' => ['Qwen3.7 Plus', 1_000_000, 65_536, true, true, 0.0, 0.0, 0.0, 0.0],
        'qwen3.8-flash' => ['Qwen3.8 Flash', 1_000_000, 131_072, true, true, 0.0, 0.0, 0.0, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => null, 'xhigh' => 'xhigh', 'max' => null]],
        'qwen3.8-max' => ['Qwen3.8 Max', 1_000_000, 131_072, true, true, 0.0, 0.0, 0.0, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => null, 'xhigh' => 'xhigh', 'max' => null]],
        'qwen4-35b-a3b' => ['Qwen4 35B-A3B', 1_000_000, 262_144, true, true, 0.0, 0.0, 0.0, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'qwen4-max' => ['Qwen4 Max', 1_000_000, 262_144, true, true, 0.0, 0.0, 0.0, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        // <<< generated
    ];

    /** @var array<string, array<int|string, mixed>> */
    private const array QWEN_TOKEN_PLAN_INDIVIDUAL_MODELS = [
        // >>> generated from models.dev — rewritten by scripts/generate-models.php
        'deepseek-v4-flash-0731' => ['DeepSeek V4 Flash 0731', 1_000_000, 384_000, true, false, 0.0, 0.0, 0.0, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'deepseek-v4-pro' => ['DeepSeek V4 Pro', 1_000_000, 384_000, true, false, 0.0, 0.0, 0.0, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => null, 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'deepseek-v4-pro-0813' => ['DeepSeek V4 Pro 0813', 1_000_000, 384_000, true, false, 0.0, 0.0, 0.0, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'deepseek-v4.1-flash' => ['DeepSeek V4.1 Flash', 1_000_000, 384_000, true, true, 0.0, 0.0, 0.0, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'deepseek-v4.1-flash-1017' => ['DeepSeek V4.1 Flash 1017', 1_000_000, 384_000, true, true, 0.0, 0.0, 0.0, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'glm-5.2' => ['GLM-5.2', 1_000_000, 131_072, true, false, 0.0, 0.0, 0.0, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => null, 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'glm-5.3' => ['GLM-5.3', 1_000_000, 131_072, true, false, 0.0, 0.0, 0.0, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'qwen3.6-flash' => ['Qwen3.6 Flash', 1_000_000, 65_536, true, true, 0.0, 0.0, 0.0, 0.0],
        'qwen3.7-max' => ['Qwen3.7 Max', 1_000_000, 131_072, true, false, 0.0, 0.0, 0.0, 0.0],
        'qwen3.7-plus' => ['Qwen3.7 Plus', 1_000_000, 65_536, true, true, 0.0, 0.0, 0.0, 0.0],
        'qwen3.8-flash' => ['Qwen3.8 Flash', 1_000_000, 131_072, true, true, 0.0, 0.0, 0.0, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => null, 'xhigh' => 'xhigh', 'max' => null]],
        'qwen3.8-max' => ['Qwen3.8 Max', 1_000_000, 131_072, true, true, 0.0, 0.0, 0.0, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => null, 'xhigh' => 'xhigh', 'max' => null]],
        'qwen4-max' => ['Qwen4 Max', 1_000_000, 262_144, true, true, 0.0, 0.0, 0.0, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        // <<< generated
    ];

    /** Upstream #7989: the Individual plan's models on the China endpoint, from `alibaba-token-plan-cn`. */
    private const array QWEN_TOKEN_PLAN_INDIVIDUAL_CN_MODELS = [
        // >>> generated from models.dev — rewritten by scripts/generate-models.php
        'deepseek-v4-flash-0731' => ['DeepSeek V4 Flash 0731', 1_000_000, 384_000, true, false, 0.0, 0.0, 0.0, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'deepseek-v4-pro' => ['DeepSeek V4 Pro', 1_000_000, 384_000, true, false, 0.0, 0.0, 0.0, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => null, 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'deepseek-v4-pro-0813' => ['DeepSeek V4 Pro 0813', 1_000_000, 384_000, true, false, 0.0, 0.0, 0.0, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'deepseek-v4.1-flash' => ['DeepSeek V4.1 Flash', 1_000_000, 384_000, true, true, 0.0, 0.0, 0.0, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'deepseek-v4.1-flash-1017' => ['DeepSeek V4.1 Flash 1017', 1_000_000, 384_000, true, true, 0.0, 0.0, 0.0, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'glm-5.2' => ['GLM-5.2', 1_000_000, 131_072, true, false, 0.0, 0.0, 0.0, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => null, 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'glm-5.3' => ['GLM-5.3', 1_000_000, 131_072, true, false, 0.0, 0.0, 0.0, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'qwen3.6-flash' => ['Qwen3.6 Flash', 1_000_000, 65_536, true, true, 0.0, 0.0, 0.0, 0.0],
        'qwen3.7-max' => ['Qwen3.7 Max', 1_000_000, 131_072, true, false, 0.0, 0.0, 0.0, 0.0],
        'qwen3.7-plus' => ['Qwen3.7 Plus', 1_000_000, 65_536, true, true, 0.0, 0.0, 0.0, 0.0],
        'qwen3.8-flash' => ['Qwen3.8 Flash', 1_000_000, 131_072, true, true, 0.0, 0.0, 0.0, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => null, 'xhigh' => 'xhigh', 'max' => null]],
        'qwen3.8-max' => ['Qwen3.8 Max', 1_000_000, 131_072, true, true, 0.0, 0.0, 0.0, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => null, 'xhigh' => 'xhigh', 'max' => null]],
        'qwen4-max' => ['Qwen4 Max', 1_000_000, 262_144, true, true, 0.0, 0.0, 0.0, 0.0, 'thinkingLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        // <<< generated
    ];

    /**
     * Together AI: models.dev's `together` entry, deprecated models left out, each row's map
     * `getTogetherThinkingLevelMap()`'s.
     *
     * @var array<string, array<int|string, mixed>>
     */
    private const array TOGETHER_MODELS = [
        // >>> generated from models.dev — rewritten by scripts/generate-models.php
        'MiniMaxAI/MiniMax-M3.1-Flash' => ['MiniMax-M3.1-Flash', 1_048_576, 524_288, true, true, 0.15, 0.6, 0.015, 0.0, 'thinkingLevelMap' => ['minimal' => null, 'low' => null, 'medium' => null], 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'Qwen/Qwen3.5-9B' => ['Qwen3.5 9B', 262_144, 65_536, true, true, 0.17, 0.25, 0.0, 0.0, 'thinkingLevelMap' => ['minimal' => null, 'low' => null, 'medium' => null]],
        'deepseek-ai/DeepSeek-V4.1-Flash' => ['DeepSeek V4.1 Flash', 1_048_576, 384_000, true, true, 0.3, 1.2, 0.006, 0.0, 'thinkingLevelMap' => ['minimal' => null, 'low' => null, 'medium' => null], 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'deepseek-ai/DeepSeek-V4.1-Flash-1017' => ['DeepSeek V4.1 Flash 1017', 1_048_576, 384_000, true, true, 0.3, 1.2, 0.006, 0.0, 'thinkingLevelMap' => ['minimal' => null, 'low' => null, 'medium' => null], 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'deepseek-ai/DeepSeek-V4.1-Flash-1017-fast' => ['DeepSeek V4.1 Flash 1017 Fast', 1_048_576, 384_000, true, true, 0.6, 2.4, 0.012, 0.0, 'thinkingLevelMap' => ['minimal' => null, 'low' => null, 'medium' => null], 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'deepseek-ai/DeepSeek-V4.1-Flash-1017-spot' => ['DeepSeek V4.1 Flash 1017 Spot', 1_048_576, 384_000, true, true, 0.2, 0.8, 0.004, 0.0, 'thinkingLevelMap' => ['minimal' => null, 'low' => null, 'medium' => null], 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'deepseek-ai/DeepSeek-V4.1-Flash-1214' => ['DeepSeek V4.1 Flash 1214', 1_048_576, 384_000, true, true, 0.24, 0.96, 0.0048, 0.0, 'thinkingLevelMap' => ['minimal' => null, 'low' => null, 'medium' => null], 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'deepseek-ai/DeepSeek-V4.1-Flash-1214-fast' => ['DeepSeek V4.1 Flash 1214 Fast', 1_048_576, 384_000, true, true, 0.48, 1.92, 0.0096, 0.0, 'thinkingLevelMap' => ['minimal' => null, 'low' => null, 'medium' => null], 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'deepseek-ai/DeepSeek-V4.1-Flash-1214-spot' => ['DeepSeek V4.1 Flash 1214 Spot', 1_048_576, 384_000, true, true, 0.09, 0.36, 0.0015, 0.0, 'thinkingLevelMap' => ['minimal' => null, 'low' => null, 'medium' => null], 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'elorian-labs/glimpse-1.0' => ['Glimpse 1.0', 262_144, 256_000, true, true, 0.6, 3.0, 0.06, 0.0, 'thinkingLevelMap' => ['minimal' => null, 'low' => null, 'medium' => null], 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => null, 'xhigh' => 'xhigh', 'max' => null]],
        'meta-models/Muse-Glimmer-30B' => ['Muse Glimmer 30B', 131_072, 131_072, true, true, 0.35, 1.5, 0.04, 0.0, 'thinkingLevelMap' => ['minimal' => null, 'low' => null, 'medium' => null], 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'meta-models/Muse-Spark-Open-816B-A42B' => ['Muse Spark Open', 1_048_576, 131_072, true, true, 1.25, 4.25, 0.15, 0.0, 'thinkingLevelMap' => ['minimal' => null, 'low' => null, 'medium' => null], 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
        'moonshotai/Kimi-K3' => ['Kimi K3', 1_048_576, 1_048_576, true, true, 3.0, 15.0, 0.3, 0.0, 'thinkingLevelMap' => ['minimal' => null, 'low' => null, 'medium' => null], 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'moonshotai/Kimi-K3.1-Pro' => ['Kimi K3.1 Pro', 1_048_576, 1_048_576, true, true, 2.0, 10.0, 0.2, 0.0, 'thinkingLevelMap' => ['minimal' => null, 'low' => null, 'medium' => null], 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'nvidia/NVIDIA-Nemotron-3.5-Super-VL' => ['Nemotron 3.5 Super VL 120B A12B', 262_144, 262_144, true, true, 0.15, 0.5, 0.02, 0.0, 'thinkingLevelMap' => ['minimal' => null, 'low' => null, 'medium' => null]],
        'ricursive-ai/Ripple-65B-Preview' => ['Ripple 65B Preview', 131_072, 131_072, true, false, 0.2, 0.6, 0.02, 0.0, 'thinkingLevelMap' => ['minimal' => null, 'low' => null, 'medium' => null]],
        'stepfun-ai/Step-5' => ['Step 5', 1_048_576, 65_536, true, true, 1.0, 2.7, 0.1, 0.0, 'thinkingLevelMap' => ['minimal' => null, 'low' => null, 'medium' => null], 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        'tencent/Hy4' => ['Hy4', 1_048_576, 65_536, true, true, 0.834, 2.501, 0.042, 0.0, 'thinkingLevelMap' => ['minimal' => null, 'low' => null, 'medium' => null], 'effortLevelMap' => ['off' => 'none', 'minimal' => null, 'low' => null, 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'thinkingmachines/Inkling-2-Small' => ['Inkling 2 Small', 1_048_576, 262_144, true, true, 0.3, 1.0, 0.03, 0.0, 'thinkingLevelMap' => ['minimal' => null, 'low' => null, 'medium' => null], 'effortLevelMap' => ['off' => null, 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'zai-org/GLM-5.2' => ['GLM-5.2', 1_048_575, 164_000, true, false, 1.4, 4.4, 0.26, 0.0, 'thinkingLevelMap' => ['minimal' => null, 'low' => null, 'medium' => null], 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => null, 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'zai-org/GLM-5.3' => ['GLM-5.3', 1_048_575, 262_144, true, false, 1.26, 3.96, 0.234, 0.0, 'thinkingLevelMap' => ['minimal' => null, 'low' => null, 'medium' => null], 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'zai-org/GLM-5.3-Flash' => ['GLM-5.3-Flash', 1_048_575, 400_000, true, true, 0.15, 0.5, 0.03, 0.0, 'thinkingLevelMap' => ['minimal' => null, 'low' => null, 'medium' => null], 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        // <<< generated
    ];

    /**
     * Vercel AI Gateway: its `/v1/models` listing's models tagged `tool-use` (`fetchAiGatewayModels()`),
     * every one on its Anthropic-compatible Messages API, priced by `getAiGatewayCost()`.
     *
     * @var array<string, array<int|string, mixed>>
     */
    private const array VERCEL_AI_GATEWAY_MODELS = [
        // >>> generated from models.dev — rewritten by scripts/generate-models.php
        'alibaba/qwen-3-14b' => ['Qwen3-14B', 40_960, 16_384, true, false, 0.12, 0.24, 0.0, 0.0],
        'alibaba/qwen-3-30b' => ['Qwen3-30B-A3B', 40_960, 16_384, true, false, 0.12, 0.5, 0.0, 0.0],
        'alibaba/qwen-3-32b' => ['Qwen 3 32B', 128_000, 8_192, true, false, 0.15, 0.6, 0.0, 0.0],
        'alibaba/qwen3-coder-30b-a3b' => ['Qwen 3 Coder 30B A3B Instruct', 262_144, 8_192, false, false, 0.15, 0.6, 0.0, 0.0],
        'alibaba/qwen3-coder-next' => ['Qwen3 Coder Next', 256_000, 256_000, false, false, 0.5, 1.2, 0.0, 0.0],
        'alibaba/qwen3-next-80b-a3b-instruct' => ['Qwen3 Next 80B A3B Instruct', 262_144, 32_768, false, false, 0.09, 1.1, 0.0, 0.0],
        'alibaba/qwen3-vl-instruct' => ['Qwen3 VL 235B A22B Instruct', 262_144, 262_144, false, true, 0.2, 0.88, 0.11, 0.0],
        'alibaba/qwen3.5-flash' => ['Qwen 3.5 Flash', 1_000_000, 64_000, true, true, 0.1, 0.4, 0.01, 0.125],
        'alibaba/qwen3.5-plus' => ['Qwen 3.5 Plus', 1_000_000, 64_000, true, true, 0.4, 2.4, 0.04, 0.5, 'tiers' => [[256_000, 0.5, 3.0, 0.05, 0.625]]],
        'alibaba/qwen3.6-27b' => ['Qwen 3.6 27B', 256_000, 256_000, true, true, 0.6, 3.6, 0.0, 0.0],
        'alibaba/qwen3.6-35b-a3b' => ['Qwen 3.6 35B A3B', 262_144, 65_536, true, true, 0.375, 2.25, 0.0, 0.0],
        'alibaba/qwen3.6-plus' => ['Qwen 3.6 Plus', 1_000_000, 64_000, true, true, 0.5, 3.0, 0.05, 0.625, 'tiers' => [[255_999, 2.0, 6.0, 0.2, 2.5]]],
        'alibaba/qwen3.7-flash' => ['Qwen 3.7 Flash', 991_000, 64_000, true, true, 0.03, 0.13, 0.006, 0.038, 'tiers' => [[31_999, 0.1, 0.4, 0.02, 0.125], [255_999, 0.2, 0.8, 0.04, 0.25]]],
        'alibaba/qwen3.7-max' => ['Qwen 3.7 Max', 991_000, 64_000, true, false, 2.5, 7.5, 0.5, 3.125],
        'alibaba/qwen3.7-plus' => ['Qwen 3.7 Plus', 1_000_000, 64_000, true, true, 0.4, 1.6, 0.08, 0.5, 'tiers' => [[255_999, 1.2, 4.8, 0.24, 1.5]]],
        'alibaba/qwen3.8-2.4t-a95b' => ['Qwen3.8 2.4T A95B', 262_144, 131_072, true, true, 2.0, 6.0, 0.25, 0.0],
        'alibaba/qwen3.8-27b' => ['Qwen3.8 27B', 262_144, 262_144, true, true, 0.5, 3.0, 0.1, 0.0],
        'alibaba/qwen3.8-flash' => ['Qwen 3.8 Flash', 991_000, 128_000, true, true, 0.15, 0.47, 0.016, 0.2],
        'alibaba/qwen3.8-max' => ['Qwen 3.8 Max', 1_000_000, 128_000, true, true, 2.0, 6.0, 0.25, 2.5],
        'alibaba/qwen3.8-max-0902' => ['Qwen3.8 Max 0902', 991_000, 128_000, true, true, 2.0, 6.0, 0.25, 2.5],
        'alibaba/qwen3.8-max-prime' => ['Qwen 3.8 Max Prime', 1_000_000, 131_072, true, true, 4.0, 12.0, 0.5, 5.0],
        'alibaba/qwen3.8-omni-flash' => ['Qwen 3.8 Omni Flash', 1_000_000, 131_072, true, true, 0.15, 0.47, 0.016, 0.0],
        'alibaba/qwen4-35b-a3b' => ['Qwen 4 35B A3B', 1_048_576, 262_144, true, true, 0.06, 0.36, 0.003, 0.0],
        'alibaba/qwen4-max' => ['Qwen 4 Max', 1_000_000, 384_000, true, true, 1.5, 4.5, 0.075, 1.875],
        'amazon/ergo-1.0' => ['Ergo 1.0', 1_048_576, 131_072, true, false, 1.0, 3.0, 0.03, 1.25],
        'amazon/nova-2-lite' => ['Nova 2 Lite', 1_000_000, 1_000_000, true, true, 0.33, 2.75, 0.0825, 0.0],
        'amazon/nova-lite' => ['Nova Lite', 300_000, 8_192, false, true, 0.06, 0.24, 0.015, 0.0],
        'amazon/nova-micro' => ['Nova Micro', 128_000, 8_192, false, false, 0.035, 0.14, 0.0087, 0.0],
        'amazon/nova-pro' => ['Nova Pro', 300_000, 8_192, false, true, 0.8, 3.2, 0.2, 0.0],
        'anthropic/claude-fable-5' => ['Claude Fable 5', 1_000_000, 128_000, true, true, 10.0, 50.0, 1.0, 12.5, 'noThinkingToggle' => true],
        'anthropic/claude-fable-5-batch' => ['Claude Fable 5 (Batch)', 1_000_000, 128_000, true, true, 5.0, 25.0, 0.5, 6.25, 'noThinkingToggle' => true],
        'anthropic/claude-fable-5.1' => ['Claude Fable 5.1', 1_000_000, 128_000, true, true, 10.0, 50.0, 0.25, 12.5, 'noThinkingToggle' => true],
        'anthropic/claude-fable-5.1-batch' => ['Claude Fable 5.1 (Batch)', 1_000_000, 128_000, true, true, 5.0, 25.0, 0.125, 6.25, 'noThinkingToggle' => true],
        'anthropic/claude-fable-5.2' => ['Claude Fable 5.2', 1_000_000, 128_000, true, true, 8.0, 40.0, 0.2, 10.0, 'noThinkingToggle' => true],
        'anthropic/claude-fable-5.2-batch' => ['Claude Fable 5.2 (Batch)', 1_000_000, 128_000, true, true, 4.0, 20.0, 0.1, 5.0, 'noThinkingToggle' => true],
        'anthropic/claude-fable-5.2-fast' => ['Claude Fable 5.2 (Fast)', 1_000_000, 128_000, true, true, 16.0, 80.0, 0.4, 20.0, 'noThinkingToggle' => true],
        'anthropic/claude-haiku-4.5' => ['Claude Haiku 4.5', 200_000, 64_000, true, true, 1.0, 5.0, 0.1, 1.25],
        'anthropic/claude-haiku-4.5-batch' => ['Claude Haiku 4.5 (Batch)', 200_000, 64_000, true, true, 0.5, 2.5, 0.05, 0.625],
        'anthropic/claude-haiku-5.5' => ['Claude Haiku 5.5', 1_000_000, 128_000, true, true, 0.1, 0.5, 0.01, 0.125, 'tiers' => [[100_000, 0.5, 2.5, 0.05, 0.625]]],
        'anthropic/claude-haiku-5.5-batch' => ['Claude Haiku 5.5 (Batch)', 1_000_000, 128_000, true, true, 0.05, 0.25, 0.005, 0.0625, 'tiers' => [[100_000, 0.25, 1.25, 0.025, 0.3125]]],
        'anthropic/claude-opus-4.5' => ['Claude Opus 4.5', 200_000, 64_000, true, true, 5.0, 25.0, 0.5, 6.25],
        'anthropic/claude-opus-4.5-batch' => ['Claude Opus 4.5 (Batch)', 200_000, 64_000, true, true, 2.5, 12.5, 0.25, 3.125],
        'anthropic/claude-opus-4.6' => ['Claude Opus 4.6', 1_000_000, 128_000, true, true, 5.0, 25.0, 0.5, 6.25],
        'anthropic/claude-opus-4.6-batch' => ['Claude Opus 4.6 (Batch)', 1_000_000, 128_000, true, true, 2.5, 12.5, 0.25, 3.125],
        'anthropic/claude-opus-4.7' => ['Claude Opus 4.7', 1_000_000, 128_000, true, true, 5.0, 25.0, 0.5, 6.25],
        'anthropic/claude-opus-4.7-batch' => ['Claude Opus 4.7 (Batch)', 1_000_000, 128_000, true, true, 2.5, 12.5, 0.25, 3.125],
        'anthropic/claude-opus-4.8' => ['Claude Opus 4.8', 1_000_000, 128_000, true, true, 5.0, 25.0, 0.5, 6.25],
        'anthropic/claude-opus-4.8-batch' => ['Claude Opus 4.8 (Batch)', 1_000_000, 128_000, true, true, 2.5, 12.5, 0.25, 3.125],
        'anthropic/claude-opus-5' => ['Claude Opus 5', 1_000_000, 128_000, true, true, 5.0, 25.0, 0.5, 6.25],
        'anthropic/claude-opus-5-batch' => ['Claude Opus 5 (Batch)', 1_000_000, 128_000, true, true, 2.5, 12.5, 0.25, 3.125],
        'anthropic/claude-opus-5-fast' => ['Claude Opus 5 (Fast)', 1_000_000, 128_000, true, true, 10.0, 50.0, 1.0, 12.5],
        'anthropic/claude-opus-5.5' => ['Claude Opus 5.5', 1_000_000, 128_000, true, true, 4.0, 20.0, 0.2, 5.0, 'noThinkingToggle' => true],
        'anthropic/claude-opus-5.5-batch' => ['Claude Opus 5.5 (Batch)', 1_000_000, 128_000, true, true, 2.0, 10.0, 0.1, 2.5, 'noThinkingToggle' => true],
        'anthropic/claude-opus-5.5-fast' => ['Claude Opus 5.5 (Fast)', 1_000_000, 128_000, true, true, 8.0, 40.0, 0.4, 10.0, 'noThinkingToggle' => true],
        'anthropic/claude-opus-5.6' => ['Claude Opus 5.6', 1_000_000, 128_000, true, true, 4.0, 20.0, 0.2, 5.0, 'noThinkingToggle' => true],
        'anthropic/claude-opus-5.6-batch' => ['Claude Opus 5.6 (Batch)', 1_000_000, 128_000, true, true, 2.0, 10.0, 0.1, 2.5, 'noThinkingToggle' => true],
        'anthropic/claude-sonnet-4.5' => ['Claude Sonnet 4.5', 1_000_000, 64_000, true, true, 3.0, 15.0, 0.3, 3.75, 'tiers' => [[200_000, 6.0, 22.5, 0.6, 7.5]]],
        'anthropic/claude-sonnet-4.6' => ['Claude Sonnet 4.6', 1_000_000, 128_000, true, true, 3.0, 15.0, 0.3, 3.75],
        'anthropic/claude-sonnet-4.6-batch' => ['Claude Sonnet 4.6 (Batch)', 1_000_000, 128_000, true, true, 1.5, 7.5, 0.15, 1.875],
        'anthropic/claude-sonnet-5' => ['Claude Sonnet 5', 1_000_000, 128_000, true, true, 2.0, 10.0, 0.2, 2.5],
        'anthropic/claude-sonnet-5-batch' => ['Claude Sonnet 5 (Batch)', 1_000_000, 128_000, true, true, 1.0, 5.0, 0.1, 1.25],
        'anthropic/claude-sonnet-5.5' => ['Claude Sonnet 5.5', 1_000_000, 128_000, true, true, 2.0, 10.0, 0.1, 2.5, 'noThinkingToggle' => true],
        'anthropic/claude-sonnet-5.5-batch' => ['Claude Sonnet 5.5 (Batch)', 1_000_000, 128_000, true, true, 1.0, 5.0, 0.05, 1.25, 'noThinkingToggle' => true],
        'anthropic/claude-sonnet-5.6' => ['Claude Sonnet 5.6', 1_000_000, 128_000, true, true, 2.0, 10.0, 0.1, 2.5, 'noThinkingToggle' => true],
        'anthropic/claude-sonnet-5.6-batch' => ['Claude Sonnet 5.6 (Batch)', 1_000_000, 128_000, true, true, 1.0, 5.0, 0.05, 1.25, 'noThinkingToggle' => true],
        'bytedance/seed-2.1-turbo' => ['Seed 2.1 Turbo', 262_144, 262_144, true, true, 0.5, 2.5, 0.1, 0.0],
        'callstack/apex' => ['Apex', 262_144, 131_072, true, true, 0.5, 3.0, 0.2, 0.0],
        'cohere/command-a' => ['Command A', 256_000, 8_000, false, false, 2.5, 10.0, 0.0, 0.0],
        'deepseek/deepseek-r1' => ['DeepSeek-R1', 128_000, 8_192, true, false, 1.35, 5.4, 0.0, 0.0],
        'deepseek/deepseek-v3.1' => ['DeepSeek V3.1', 163_840, 128_000, true, false, 0.25, 0.95, 0.13, 0.0],
        'deepseek/deepseek-v3.2' => ['DeepSeek V3.2', 128_000, 8_000, false, false, 0.62, 1.85, 0.0, 0.0],
        'deepseek/deepseek-v3.2-thinking' => ['DeepSeek V3.2 Thinking', 128_000, 8_000, false, false, 0.62, 1.85, 0.0, 0.0],
        'deepseek/deepseek-v4-flash' => ['DeepSeek V4 Flash', 1_000_000, 384_000, true, false, 0.13, 0.26, 0.028, 0.0],
        'deepseek/deepseek-v4-flash-0731' => ['DeepSeek V4 Flash 0731', 1_000_000, 384_000, true, false, 0.13, 0.26, 0.028, 0.0],
        'deepseek/deepseek-v4-flash-vision-exp' => ['DeepSeek V4 Flash Vision Exp', 1_048_576, 1_048_576, true, true, 0.2156, 0.6468, 0.0068, 0.0],
        'deepseek/deepseek-v4-pro' => ['DeepSeek V4 Pro', 1_048_600, 1_048_600, true, false, 1.32, 3.96, 0.132, 0.0],
        'deepseek/deepseek-v4-pro-0813' => ['DeepSeek V4 Pro 0813', 1_048_600, 1_048_600, true, false, 1.32, 3.96, 0.132, 0.0],
        'deepseek/deepseek-v4.1-flash' => ['DeepSeek V4.1 Flash', 1_048_576, 32_768, true, true, 0.3, 1.2, 0.007, 0.0],
        'deepseek/deepseek-v4.1-flash-1017' => ['DeepSeek V4.1 Flash 1017', 1_048_576, 262_144, true, true, 0.3, 1.2, 0.007, 0.0],
        'deepseek/deepseek-v4.1-flash-1017-fast' => ['DeepSeek V4.1 Flash 1017 Fast', 1_048_576, 262_144, true, true, 0.6, 2.4, 0.014, 0.0],
        'deepseek/deepseek-v4.1-flash-1017-ultrafast' => ['DeepSeek V4.1 Flash 1017 Ultrafast', 1_048_576, 1_048_576, true, true, 1.2, 4.8, 0.024, 0.0],
        'deepseek/deepseek-v4.1-flash-1214' => ['DeepSeek V4.1 Flash 1214', 1_048_576, 262_144, true, true, 0.25, 1.0, 0.005, 0.0],
        'deepseek/deepseek-v4.1-flash-1214-fast' => ['DeepSeek V4.1 Flash 1214 Fast', 1_048_576, 262_144, true, true, 0.5, 2.0, 0.01, 0.0],
        'deepseek/deepseek-v4.1-flash-1214-ultrafast' => ['DeepSeek V4.1 Flash 1214 Ultrafast', 1_048_576, 1_048_576, true, true, 0.375, 1.5, 0.0075, 0.0],
        'deepseek/deepseek-v4.1-flash-fast' => ['DeepSeek V4.1 Flash Fast', 1_048_576, 32_768, true, true, 0.6, 2.4, 0.014, 0.0],
        'fireworks/ember-1' => ['Ember-1', 1_048_576, 1_048_576, true, true, 3.0, 15.0, 0.3, 0.0],
        'google/gemini-2.5-flash' => ['Gemini 2.5 Flash', 1_000_000, 65_535, true, true, 0.3, 2.5, 0.03, 0.0],
        'google/gemini-2.5-flash-lite' => ['Gemini 2.5 Flash Lite', 1_048_576, 65_535, true, true, 0.1, 0.4, 0.01, 0.0],
        'google/gemini-2.5-flash-lite-batch' => ['Gemini 2.5 Flash Lite (Batch)', 1_048_576, 65_535, true, true, 0.05, 0.2, 0.01, 0.0],
        'google/gemini-2.5-pro' => ['Gemini 2.5 Pro', 1_048_576, 65_535, true, true, 1.25, 10.0, 0.125, 0.0, 'tiers' => [[200_000, 2.5, 15.0, 0.25, 0.0]]],
        'google/gemini-3-flash' => ['Gemini 3 Flash', 1_000_000, 65_000, true, true, 0.5, 3.0, 0.05, 0.0, 'tiers' => [[200_000, 0.5, 3.0, 0.05, 0.0]]],
        'google/gemini-3-flash-batch' => ['Gemini 3 Flash (Batch)', 1_000_000, 64_000, true, true, 0.25, 1.5, 0.05, 0.0, 'tiers' => [[200_000, 0.25, 1.5, 0.05, 0.0]]],
        'google/gemini-3.1-flash-lite' => ['Gemini 3.1 Flash Lite', 1_000_000, 65_000, true, true, 0.25, 1.5, 0.03, 0.0],
        'google/gemini-3.1-flash-lite-batch' => ['Gemini 3.1 Flash Lite (Batch)', 1_000_000, 65_000, true, true, 0.125, 0.75, 0.015, 0.0],
        'google/gemini-3.1-pro-preview' => ['Gemini 3.1 Pro Preview', 1_000_000, 64_000, true, true, 2.0, 12.0, 0.2, 0.0, 'tiers' => [[200_000, 4.0, 18.0, 0.4, 0.0]]],
        'google/gemini-3.1-pro-preview-batch' => ['Gemini 3.1 Pro Preview (Batch)', 1_000_000, 64_000, true, true, 1.0, 6.0, 0.2, 0.0, 'tiers' => [[200_000, 2.0, 9.0, 0.4, 0.0]]],
        'google/gemini-3.5-flash' => ['Gemini 3.5 Flash', 1_000_000, 64_000, true, true, 1.5, 9.0, 0.15, 0.0],
        'google/gemini-3.5-flash-lite' => ['Gemini 3.5 Flash Lite', 1_000_000, 65_000, true, true, 0.3, 2.5, 0.03, 0.0],
        'google/gemini-3.5-flash-lite-batch' => ['Gemini 3.5 Flash Lite (Batch)', 1_000_000, 65_000, true, true, 0.15, 1.25, 0.015, 0.0],
        'google/gemini-3.6-flash' => ['Gemini 3.6 Flash', 1_000_000, 64_000, true, true, 1.5, 7.5, 0.15, 0.0],
        'google/gemini-3.6-flash-batch' => ['Gemini 3.6 Flash (Batch)', 1_000_000, 64_000, true, true, 0.75, 3.75, 0.075, 0.0],
        'google/gemini-3.7-flash' => ['Gemini 3.7 Flash', 1_000_000, 65_535, true, true, 1.5, 7.5, 0.15, 0.0],
        'google/gemini-3.8-flash' => ['Gemini 3.8 Flash', 1_000_000, 65_535, true, true, 1.5, 7.5, 0.15, 0.0],
        'google/gemini-4-argon' => ['Gemini 4 Argon', 1_000_000, 1_000_000, true, true, 4.0, 20.0, 0.2, 0.0],
        'google/gemini-4-carbon' => ['Gemini 4 Carbon', 1_000_000, 1_000_000, true, true, 4.0, 20.0, 0.2, 0.0],
        'google/gemini-4-hydrogen' => ['Gemini 4 Hydrogen', 1_000_000, 1_000_000, true, true, 1.5, 7.5, 0.075, 0.0],
        'google/gemini-4-neon' => ['Gemini 4 Neon', 1_048_576, 1_048_576, true, true, 3.0, 15.0, 0.15, 0.0],
        'google/gemini-4-neon-fast' => ['Gemini 4 Neon (Fast)', 1_048_576, 1_048_576, true, true, 6.0, 30.0, 0.3, 0.0],
        'google/gemini-helium' => ['Gemini Helium', 1_048_576, 1_048_576, true, true, 1.5, 7.5, 0.075, 0.0],
        'google/gemma-4-26b-a4b-it' => ['Gemma 4 26B A4B IT', 262_144, 131_072, true, true, 0.15, 0.6, 0.015, 0.0],
        'google/gemma-4-31b-it' => ['Gemma 4 31B IT', 256_000, 131_072, true, true, 0.14, 0.4, 0.0, 0.0],
        'humansand/ampersand-v0.1' => ['Ampersand v0.1', 1_000_000, 32_768, true, false, 1.0, 5.2, 0.2, 0.0],
        'inclusionai/ling-3.0-flash' => ['Ling 3.0 Flash', 256_000, 32_000, true, false, 0.021, 0.063, 0.0042, 0.0],
        'inclusionai/ling-3.0-flash-fin' => ['Ling 3.0 Flash Fin', 256_000, 32_000, true, false, 0.075, 0.22, 0.015, 0.0],
        'inclusionai/ling-3.0-flash-sante' => ['Ling 3.0 Flash Sante', 256_000, 32_000, true, false, 0.075, 0.22, 0.015, 0.0],
        'inclusionai/ling-3.0-flash-vl' => ['Ling 3.0 Flash VL', 256_000, 32_000, true, true, 0.075, 0.22, 0.015, 0.0],
        'inclusionai/ling-3.1-flash' => ['Ling 3.1 Flash', 262_144, 32_768, true, false, 0.3, 0.9, 0.06, 0.0],
        'inclusionai/ling-3.1-flash-1019' => ['Ling 3.1 Flash 1019', 1_000_000, 262_144, true, false, 0.3, 0.9, 0.06, 0.0],
        'interfaze/interfaze-beta' => ['Interfaze Beta', 1_000_000, 32_000, true, true, 1.5, 3.5, 0.0, 0.0],
        'liquid/lfm2.5-24b-a2b' => ['LFM2.5-24B-A2B', 128_000, 8_200, true, false, 0.05, 0.7, 0.025, 0.0],
        'meituan/longcat-2.5' => ['LongCat 2.5', 1_048_576, 131_072, true, true, 0.3, 1.2, 0.006, 0.0],
        'meta/llama-3.1-70b' => ['Llama 3.1 70B Instruct', 128_000, 8_192, false, false, 0.72, 0.72, 0.0, 0.0],
        'meta/llama-3.1-8b' => ['Llama 3.1 8B Instruct', 128_000, 8_192, false, false, 0.22, 0.22, 0.0, 0.0],
        'meta/llama-3.3-70b' => ['Llama 3.3 70B Instruct', 128_000, 8_192, false, false, 0.72, 0.72, 0.0, 0.0],
        'meta/llama-4-maverick' => ['Llama 4 Maverick 17B Instruct', 128_000, 8_192, false, true, 0.24, 0.97, 0.0, 0.0],
        'meta/llama-4-scout' => ['Llama 4 Scout 17B Instruct', 128_000, 8_192, false, true, 0.17, 0.66, 0.0, 0.0],
        'meta/muse-ember' => ['Muse Ember', 1_048_576, 1_048_576, true, true, 0.1, 0.5, 0.004, 0.0],
        'meta/muse-ember-1.1' => ['Muse Ember 1.1', 1_048_576, 1_048_576, true, true, 0.07, 0.35, 0.002, 0.0],
        'meta/muse-glimmer-1.5' => ['Muse Glimmer 1.5', 1_048_576, 1_048_576, true, true, 0.3, 1.2, 0.04, 0.0],
        'meta/muse-glimmer-30b' => ['Muse Glimmer 30B', 131_072, 131_072, true, true, 0.35, 1.5, 0.04, 0.0],
        'meta/muse-spark-1.1' => ['Muse Spark 1.1', 1_048_576, 1_048_576, true, true, 1.25, 4.25, 0.15, 0.0],
        'meta/muse-spark-1.2' => ['Muse Spark 1.2', 1_048_576, 1_048_576, true, true, 1.25, 4.25, 0.15, 0.0],
        'meta/muse-spark-1.3' => ['Muse Spark 1.3', 1_048_576, 1_048_576, true, true, 1.25, 4.25, 0.15, 0.0],
        'meta/muse-spark-open' => ['Muse Spark Open', 1_048_576, 1_048_576, true, true, 1.25, 4.25, 0.15, 0.0],
        'meta/muse-wonder-1.0' => ['Muse Wonder', 1_048_576, 1_048_576, true, true, 4.0, 20.0, 0.2, 0.0],
        'minimax/minimax-m2.1' => ['MiniMax M2.1', 204_800, 131_072, true, false, 0.3, 1.2, 0.15, 0.0],
        'minimax/minimax-m2.5' => ['MiniMax M2.5', 1_000_000, 8_192, true, false, 0.3, 1.2, 0.0, 0.0],
        'minimax/minimax-m3' => ['MiniMax M3', 1_000_000, 1_000_000, true, true, 0.3, 1.2, 0.06, 0.0, 'tiers' => [[511_999, 1.2, 4.8, 0.24, 0.0]]],
        'minimax/minimax-m3.1-flash' => ['MiniMax-M3.1-Flash', 1_000_000, 524_288, true, true, 0.15, 0.6, 0.015, 0.0],
        'minimax/minimax-m4' => ['MiniMax M4', 1_048_576, 1_048_576, true, true, 0.8, 3.1, 0.05, 0.0],
        'mistral/ministral-14b' => ['Ministral 14B', 262_144, 256_000, false, true, 0.2, 0.2, 0.02, 0.0],
        'mistral/ministral-3b' => ['Ministral 3B', 131_072, 4_000, false, true, 0.1, 0.1, 0.01, 0.0],
        'mistral/ministral-8b' => ['Ministral 8B', 262_144, 4_000, false, true, 0.15, 0.15, 0.015, 0.0],
        'mistral/mistral-5-flash' => ['Mistral 5 Flash', 1_048_576, 262_144, true, true, 0.21, 0.6, 0.025, 0.0],
        'mistral/mistral-5-nano' => ['Mistral 5 Nano', 1_048_576, 262_144, true, true, 0.105, 0.3, 0.0125, 0.0],
        'mistral/mistral-large-3' => ['Mistral Large 3', 262_144, 256_000, false, true, 0.5, 1.5, 0.05, 0.0],
        'mistral/mistral-large-4' => ['Mistral Large 4', 1_048_576, 262_144, true, true, 0.7, 2.1, 0.07, 0.0],
        'mistral/mistral-medium-3.5' => ['Mistral Medium Latest', 262_144, 256_000, true, true, 1.5, 7.5, 0.15, 0.0],
        'mistral/mistral-nemo' => ['Mistral Nemo 12B', 131_072, 131_072, false, false, 0.029, 0.03, 0.0, 0.0],
        'mistral/mistral-small' => ['Mistral Small', 262_144, 4_000, false, true, 0.15, 0.6, 0.015, 0.0],
        'mixedbread/toast-1' => ['Toast 1', 131_000, 4_000, false, false, 0.3, 0.72, 0.036, 0.0],
        'moonshotai/kimi-k2.5' => ['Kimi K2.5', 256_000, 256_000, true, true, 0.6, 3.0, 0.0, 0.0],
        'moonshotai/kimi-k2.6' => ['Kimi K2.6', 262_144, 262_144, true, true, 0.95, 4.0, 0.19, 0.0],
        'moonshotai/kimi-k3' => ['Kimi K3', 1_000_000, 131_072, true, true, 3.0, 15.0, 0.3, 0.0],
        'moonshotai/kimi-k3-fast' => ['Kimi K3 Fast', 1_000_000, 131_072, true, true, 6.0, 22.5, 0.6, 0.0],
        'moonshotai/kimi-k3.1-pro' => ['Kimi K3.1 Pro', 1_000_000, 131_072, true, true, 2.0, 10.0, 0.2, 0.0],
        'moonshotai/kimi-k3.1-pro-highspeed' => ['Kimi K3.1 Pro Highspeed', 1_048_576, 131_072, true, true, 4.0, 20.0, 0.2, 5.0],
        'moonshotai/kimi-k3.2-flash' => ['Kimi K3.2 Flash', 1_048_576, 131_072, true, true, 0.3, 1.2, 0.006, 0.0],
        'nvidia/nemotron-3-super-120b-a12b' => ['NVIDIA Nemotron 3 Super 120B A12B', 256_000, 32_000, true, false, 0.15, 0.65, 0.0, 0.0],
        'nvidia/nemotron-3-ultra-550b-a55b' => ['Nemotron 3 Ultra', 1_000_000, 65_000, true, false, 0.6, 2.4, 0.12, 0.0],
        'nvidia/nemotron-3.5-lightning' => ['Nemotron 3.5 Lightning 30B', 262_144, 131_072, true, false, 0.06, 0.16, 0.03, 0.0],
        'nvidia/nemotron-3.5-lightning-free' => ['Nemotron 3.5 Lightning Free', 1_000_000, 65_000, true, false, 0.0, 0.0, 0.0, 0.0],
        'nvidia/nemotron-3.5-super-vl' => ['NVIDIA Nemotron 3.5 Super VL', 1_048_576, 1_048_576, true, true, 0.2, 0.5, 0.04, 0.0],
        'nvidia/nemotron-nano-12b-v2-vl' => ['Nvidia Nemotron Nano 12B V2 VL', 131_072, 131_072, true, true, 0.2, 0.6, 0.0, 0.0],
        'nvidia/nemotron-nano-9b-v2' => ['Nvidia Nemotron Nano 9B V2', 131_072, 131_072, true, false, 0.06, 0.23, 0.0, 0.0],
        'openai/gpt-4.1' => ['GPT-4.1', 1_047_576, 32_768, false, true, 2.0, 8.0, 0.5, 0.0],
        'openai/gpt-4.1-batch' => ['GPT-4.1 (Batch)', 1_047_576, 32_768, false, true, 1.0, 4.0, 0.25, 0.0],
        'openai/gpt-4.1-fast' => ['GPT-4.1 (Fast)', 1_047_576, 32_768, false, true, 3.5, 14.0, 0.875, 0.0],
        'openai/gpt-4.1-mini' => ['GPT-4.1 mini', 1_047_576, 32_768, false, true, 0.4, 1.6, 0.1, 0.0],
        'openai/gpt-4.1-mini-batch' => ['GPT-4.1 mini (Batch)', 1_047_576, 32_768, false, true, 0.2, 0.8, 0.05, 0.0],
        'openai/gpt-4.1-mini-fast' => ['GPT-4.1 mini (Fast)', 1_047_576, 32_768, false, true, 0.7, 2.8, 0.175, 0.0],
        'openai/gpt-4.1-nano' => ['GPT-4.1 nano', 1_047_576, 32_768, false, true, 0.1, 0.4, 0.03, 0.0],
        'openai/gpt-4o' => ['GPT-4o', 128_000, 16_384, false, true, 2.5, 10.0, 1.25, 0.0],
        'openai/gpt-4o-batch' => ['GPT-4o (Batch)', 128_000, 16_384, false, true, 1.25, 5.0, 0.625, 0.0],
        'openai/gpt-4o-fast' => ['GPT-4o (Fast)', 128_000, 16_384, false, true, 4.25, 17.0, 2.125, 0.0],
        'openai/gpt-4o-mini' => ['GPT-4o mini', 128_000, 16_384, false, true, 0.15, 0.6, 0.075, 0.0],
        'openai/gpt-4o-mini-batch' => ['GPT-4o mini (Batch)', 128_000, 16_384, false, true, 0.075, 0.3, 0.0375, 0.0],
        'openai/gpt-4o-mini-fast' => ['GPT-4o mini (Fast)', 128_000, 16_384, false, true, 0.25, 1.0, 0.125, 0.0],
        'openai/gpt-5' => ['GPT-5', 400_000, 128_000, true, true, 1.25, 10.0, 0.13, 0.0],
        'openai/gpt-5-codex' => ['GPT-5-Codex', 400_000, 128_000, true, true, 1.25, 10.0, 0.13, 0.0],
        'openai/gpt-5-mini' => ['GPT-5 mini', 400_000, 128_000, true, true, 0.25, 2.0, 0.03, 0.0],
        'openai/gpt-5-nano' => ['GPT-5 nano', 400_000, 128_000, true, true, 0.05, 0.4, 0.01, 0.0],
        'openai/gpt-5.1-codex' => ['GPT-5.1-Codex', 400_000, 128_000, true, true, 1.25, 10.0, 0.13, 0.0],
        'openai/gpt-5.1-codex-max' => ['GPT 5.1 Codex Max', 400_000, 128_000, true, true, 1.25, 10.0, 0.125, 0.0],
        'openai/gpt-5.1-codex-mini' => ['GPT 5.1 Codex Mini', 400_000, 128_000, true, true, 0.25, 2.0, 0.03, 0.0],
        'openai/gpt-5.1-thinking' => ['GPT 5.1 Thinking', 400_000, 128_000, true, true, 1.25, 10.0, 0.125, 0.0],
        'openai/gpt-5.1-thinking-fast' => ['GPT 5.1 Thinking (Fast)', 400_000, 128_000, true, true, 2.5, 20.0, 0.25, 0.0],
        'openai/gpt-5.2' => ['GPT 5.2', 400_000, 128_000, true, true, 1.75, 14.0, 0.175, 0.0],
        'openai/gpt-5.2-batch' => ['GPT 5.2 (Batch)', 400_000, 128_000, true, true, 0.875, 7.0, 0.0875, 0.0],
        'openai/gpt-5.2-codex' => ['GPT 5.2 Codex', 400_000, 128_000, true, true, 1.75, 14.0, 0.175, 0.0],
        'openai/gpt-5.2-fast' => ['GPT 5.2 (Fast)', 400_000, 128_000, true, true, 3.5, 28.0, 0.35, 0.0],
        'openai/gpt-5.2-pro' => ['GPT 5.2 ', 400_000, 128_000, true, true, 21.0, 168.0, 0.0, 0.0],
        'openai/gpt-5.3-codex' => ['GPT 5.3 Codex', 400_000, 128_000, true, true, 1.75, 14.0, 0.175, 0.0],
        'openai/gpt-5.3-codex-fast' => ['GPT 5.3 Codex (Fast)', 400_000, 128_000, true, true, 3.5, 28.0, 0.35, 0.0],
        'openai/gpt-5.4' => ['GPT 5.4', 1_050_000, 128_000, true, true, 2.5, 15.0, 0.25, 0.0, 'tiers' => [[271_999, 5.0, 22.5, 0.5, 0.0]]],
        'openai/gpt-5.4-batch' => ['GPT 5.4 (Batch)', 1_050_000, 128_000, true, true, 1.25, 7.5, 0.125, 0.0, 'tiers' => [[271_999, 2.5, 11.25, 0.25, 0.0]]],
        'openai/gpt-5.4-fast' => ['GPT 5.4 (Fast)', 1_050_000, 128_000, true, true, 5.0, 30.0, 0.5, 0.0],
        'openai/gpt-5.4-mini' => ['GPT 5.4 Mini', 400_000, 128_000, true, true, 0.75, 4.5, 0.075, 0.0],
        'openai/gpt-5.4-mini-batch' => ['GPT 5.4 Mini (Batch)', 400_000, 128_000, true, true, 0.375, 2.25, 0.0375, 0.0],
        'openai/gpt-5.4-mini-fast' => ['GPT 5.4 Mini (Fast)', 400_000, 128_000, true, true, 1.5, 9.0, 0.15, 0.0],
        'openai/gpt-5.4-nano' => ['GPT 5.4 Nano', 400_000, 128_000, true, true, 0.2, 1.25, 0.02, 0.0],
        'openai/gpt-5.4-nano-batch' => ['GPT 5.4 Nano (Batch)', 400_000, 128_000, true, true, 0.1, 0.625, 0.01, 0.0],
        'openai/gpt-5.4-pro' => ['GPT 5.4 Pro', 1_050_000, 128_000, true, true, 30.0, 180.0, 0.0, 0.0, 'tiers' => [[271_999, 60.0, 270.0, 0.0, 0.0]]],
        'openai/gpt-5.5' => ['GPT 5.5', 1_000_000, 128_000, true, true, 5.0, 30.0, 0.5, 0.0, 'tiers' => [[271_999, 10.0, 45.0, 1.0, 0.0]]],
        'openai/gpt-5.5-batch' => ['GPT 5.5 (Batch)', 1_000_000, 128_000, true, true, 2.5, 15.0, 0.25, 0.0, 'tiers' => [[271_999, 5.0, 22.5, 0.5, 0.0]]],
        'openai/gpt-5.5-fast' => ['GPT 5.5 (Fast)', 1_000_000, 128_000, true, true, 12.5, 75.0, 1.25, 0.0],
        'openai/gpt-5.5-pro' => ['GPT 5.5 Pro', 1_000_000, 128_000, true, true, 30.0, 180.0, 0.0, 0.0, 'tiers' => [[271_999, 60.0, 270.0, 0.0, 0.0]]],
        'openai/gpt-5.5-pro-batch' => ['GPT 5.5 Pro (Batch)', 1_000_000, 128_000, true, true, 15.0, 90.0, 0.0, 0.0, 'tiers' => [[271_999, 30.0, 135.0, 0.0, 0.0]]],
        'openai/gpt-5.6-luna' => ['GPT 5.6 Luna', 1_050_000, 128_000, true, true, 0.2, 1.2, 0.02, 0.25, 'tiers' => [[271_999, 0.4, 1.8, 0.04, 0.5]]],
        'openai/gpt-5.6-luna-batch' => ['GPT 5.6 Luna (Batch)', 1_050_000, 128_000, true, true, 0.1, 0.6, 0.01, 0.125, 'tiers' => [[271_999, 0.2, 0.9, 0.02, 0.25]]],
        'openai/gpt-5.6-luna-fast' => ['GPT 5.6 Luna (Fast)', 1_050_000, 128_000, true, true, 0.4, 2.4, 0.04, 0.5, 'tiers' => [[271_999, 0.8, 3.6, 0.08, 1.0]]],
        'openai/gpt-5.6-sol' => ['GPT 5.6 Sol', 1_050_000, 128_000, true, true, 5.0, 30.0, 0.5, 6.25, 'tiers' => [[271_999, 10.0, 45.0, 1.0, 12.5]]],
        'openai/gpt-5.6-sol-batch' => ['GPT 5.6 Sol (Batch)', 1_050_000, 128_000, true, true, 2.5, 15.0, 0.25, 3.125, 'tiers' => [[271_999, 5.0, 22.5, 0.5, 6.25]]],
        'openai/gpt-5.6-sol-fast' => ['GPT 5.6 Sol (Fast)', 1_050_000, 128_000, true, true, 10.0, 60.0, 1.0, 12.5, 'tiers' => [[271_999, 20.0, 90.0, 2.0, 25.0]]],
        'openai/gpt-5.6-terra' => ['GPT 5.6 Terra', 1_050_000, 128_000, true, true, 2.0, 12.0, 0.2, 2.5, 'tiers' => [[271_999, 4.0, 18.0, 0.4, 5.0]]],
        'openai/gpt-5.6-terra-batch' => ['GPT 5.6 Terra (Batch)', 1_050_000, 128_000, true, true, 1.0, 6.0, 0.1, 1.25, 'tiers' => [[271_999, 2.0, 9.0, 0.2, 2.5]]],
        'openai/gpt-5.6-terra-fast' => ['GPT 5.6 Terra (Fast)', 1_050_000, 128_000, true, true, 4.0, 24.0, 0.4, 5.0, 'tiers' => [[271_999, 8.0, 36.0, 0.8, 10.0]]],
        'openai/gpt-6-astra' => ['GPT-6 Astra', 1_050_000, 128_000, true, true, 10.0, 50.0, 1.0, 12.5, 'tiers' => [[272_000, 20.0, 75.0, 2.0, 25.0]]],
        'openai/gpt-6-astra-batch' => ['GPT-6 Astra (Batch)', 1_050_000, 128_000, true, true, 5.0, 25.0, 0.5, 6.25, 'tiers' => [[272_000, 10.0, 37.5, 1.0, 12.5]]],
        'openai/gpt-6-astra-fast' => ['GPT-6 Astra (Fast)', 1_050_000, 128_000, true, true, 20.0, 100.0, 2.0, 25.0, 'tiers' => [[272_000, 40.0, 150.0, 4.0, 50.0]]],
        'openai/gpt-6-luna' => ['GPT-6 Luna', 1_050_000, 128_000, true, true, 0.1, 0.5, 0.01, 0.125, 'tiers' => [[272_000, 0.2, 0.75, 0.02, 0.25]]],
        'openai/gpt-6-luna-batch' => ['GPT-6 Luna (Batch)', 1_050_000, 128_000, true, true, 0.05, 0.25, 0.005, 0.0625, 'tiers' => [[272_000, 0.1, 0.375, 0.01, 0.125]]],
        'openai/gpt-6-luna-fast' => ['GPT-6 Luna (Fast)', 1_050_000, 128_000, true, true, 0.2, 1.0, 0.02, 0.25, 'tiers' => [[272_000, 0.4, 1.5, 0.04, 0.5]]],
        'openai/gpt-6-sol' => ['GPT-6 Sol', 1_050_000, 128_000, true, true, 2.0, 10.0, 0.2, 2.5, 'tiers' => [[272_000, 4.0, 15.0, 0.4, 5.0]]],
        'openai/gpt-6-sol-batch' => ['GPT-6 Sol (Batch)', 1_050_000, 128_000, true, true, 1.0, 5.0, 0.1, 1.25, 'tiers' => [[272_000, 2.0, 7.5, 0.2, 2.5]]],
        'openai/gpt-6-sol-fast' => ['GPT-6 Sol (Fast)', 1_050_000, 128_000, true, true, 4.0, 20.0, 0.4, 5.0, 'tiers' => [[272_000, 8.0, 30.0, 0.8, 10.0]]],
        'openai/gpt-6.1-sol' => ['GPT-6.1 Sol', 1_050_000, 128_000, true, true, 2.0, 10.0, 0.1, 2.5, 'tiers' => [[272_000, 4.0, 15.0, 0.2, 5.0]]],
        'openai/gpt-6.1-sol-batch' => ['GPT-6.1 Sol (Batch)', 1_050_000, 128_000, true, true, 1.0, 5.0, 0.05, 1.25, 'tiers' => [[272_000, 2.0, 7.5, 0.1, 2.5]]],
        'openai/gpt-6.1-sol-fast' => ['GPT-6.1 Sol (Fast)', 1_050_000, 128_000, true, true, 4.0, 20.0, 0.2, 5.0, 'tiers' => [[272_000, 8.0, 30.0, 0.4, 10.0]]],
        'openai/gpt-6.1-terra' => ['GPT-6.1 Terra', 1_050_000, 128_000, true, true, 1.0, 5.0, 0.05, 1.25, 'tiers' => [[272_000, 2.0, 7.5, 0.1, 2.5]]],
        'openai/gpt-6.1-terra-fast' => ['GPT-6.1 Terra (Fast)', 1_050_000, 128_000, true, true, 2.0, 10.0, 0.1, 2.5, 'tiers' => [[272_000, 4.0, 15.0, 0.2, 5.0]]],
        'openai/gpt-6.2-astra' => ['GPT-6.2 Astra', 1_050_000, 128_000, true, true, 8.0, 40.0, 0.4, 10.0, 'tiers' => [[272_000, 16.0, 60.0, 0.8, 20.0]]],
        'openai/gpt-6.2-astra-fast' => ['GPT-6.2 Astra (Fast)', 1_050_000, 128_000, true, true, 16.0, 80.0, 0.8, 20.0, 'tiers' => [[272_000, 32.0, 120.0, 1.6, 40.0]]],
        'openai/gpt-6.2-sol' => ['GPT-6.2 Sol', 1_050_000, 128_000, true, true, 2.0, 10.0, 0.1, 2.5, 'tiers' => [[272_000, 4.0, 15.0, 0.2, 5.0]]],
        'openai/gpt-6.2-sol-fast' => ['GPT-6.2 Sol (Fast)', 1_050_000, 128_000, true, true, 4.0, 20.0, 0.2, 5.0, 'tiers' => [[272_000, 8.0, 30.0, 0.4, 10.0]]],
        'openai/gpt-6.3-astra' => ['GPT-6.3 Astra', 1_050_000, 128_000, true, true, 8.0, 40.0, 0.4, 10.0, 'tiers' => [[272_000, 16.0, 60.0, 0.8, 20.0]]],
        'openai/gpt-6.3-astra-fast' => ['GPT-6.3 Astra (Fast)', 1_050_000, 128_000, true, true, 16.0, 80.0, 0.8, 20.0, 'tiers' => [[272_000, 32.0, 120.0, 1.6, 40.0]]],
        'openai/gpt-oss-120b' => ['GPT OSS 120B', 131_072, 131_072, true, false, 0.1, 0.5, 0.1, 0.0],
        'openai/gpt-oss-20b' => ['GPT OSS 20B', 131_072, 8_192, true, false, 0.03, 0.14, 0.0, 0.0],
        'openai/gpt-oss-safeguard-120b' => ['GPT OSS Safeguard 120B', 128_000, 16_000, true, false, 0.15, 0.6, 0.0, 0.0],
        'openai/gpt-oss-safeguard-20b' => ['GPT OSS Safeguard 20B', 128_000, 16_000, true, false, 0.07, 0.2, 0.0, 0.0],
        'openai/o3-mini' => ['o3-mini', 200_000, 100_000, true, false, 1.1, 4.4, 0.55, 0.0],
        'paperinstruments/ultramarine-1-flash' => ['Ultramarine 1 Flash', 1_048_576, 131_000, true, true, 0.15, 0.5, 0.03, 0.0],
        'particle/particle-1' => ['Particle-1', 1_048_576, 1_048_576, true, true, 0.07, 0.5, 0.03, 0.0],
        'quiverai/arrow-2' => ['Arrow 2', 131_072, 131_072, true, true, 4.0, 20.0, 0.4, 5.0],
        'quiverai/arrow-2-telos' => ['Arrow 2 Telos', 131_072, 131_072, true, true, 6.0, 30.0, 0.6, 7.5],
        'quiverai/arrow-2.5' => ['Arrow 2.5', 131_072, 65_536, true, true, 4.0, 20.0, 0.4, 5.0],
        'quiverai/arrow-2.5-telos' => ['Arrow 2.5 Telos', 131_072, 125_000, true, true, 6.0, 30.0, 0.6, 7.5],
        'recursive/flint-v1.1' => ['Flint v1.1', 262_144, 262_144, true, false, 0.0, 0.0, 0.0, 0.0],
        'reflection/beam' => ['Beam 1.0', 1_048_576, 131_072, true, false, 0.125, 0.4, 0.015, 0.0],
        'reflection/beam-contributor' => ['Beam 1.0 Contributor', 1_048_576, 131_072, true, false, 0.0, 0.0, 0.0, 0.0],
        'sakana/fugu-max' => ['Fugu Max', 1_000_000, 1_000_000, true, true, 2.0, 6.0, 0.25, 0.0],
        'sakana/fugu-ultra' => ['Fugu Ultra', 1_000_000, 1_000_000, true, true, 5.0, 30.0, 0.5, 0.0, 'tiers' => [[272_000, 10.0, 45.0, 1.0, 0.0]]],
        'sakana/fugu-ultra-v2' => ['Fugu Ultra v2', 1_000_000, 1_000_000, true, true, 5.0, 30.0, 0.5, 0.0, 'tiers' => [[272_000, 10.0, 45.0, 1.0, 0.0]]],
        'sakana/namazu' => ['Sakana Namazu', 256_000, 256_000, true, true, 1.9, 6.0, 0.3, 0.0],
        'scaledown/toolcall' => ['Toolcall', 1_000_000, 4_096, false, false, 0.05, 0.0, 0.0, 0.0],
        'spacexai/grok-4.20-multi-agent' => ['Grok 4.20 Multi-Agent', 2_000_000, 2_000_000, true, true, 1.25, 2.5, 0.2, 0.0, 'tiers' => [[200_000, 2.5, 5.0, 0.4, 0.0]]],
        'spacexai/grok-4.20-multi-agent-batch' => ['Grok 4.20 Multi-Agent (Batch)', 2_000_000, 2_000_000, true, true, 1.0, 2.0, 0.16, 0.0, 'tiers' => [[200_000, 2.0, 4.0, 0.32, 0.0]]],
        'spacexai/grok-4.20-multi-agent-beta' => ['Grok 4.20 Multi Agent Beta', 2_000_000, 2_000_000, true, true, 1.25, 2.5, 0.2, 0.0, 'tiers' => [[200_000, 2.5, 5.0, 0.4, 0.0]]],
        'spacexai/grok-4.20-non-reasoning' => ['Grok 4.20 Non-Reasoning', 2_000_000, 2_000_000, false, true, 1.25, 2.5, 0.2, 0.0, 'tiers' => [[200_000, 2.5, 5.0, 0.4, 0.0]]],
        'spacexai/grok-4.20-non-reasoning-batch' => ['Grok 4.20 Non-Reasoning (Batch)', 2_000_000, 2_000_000, false, true, 1.0, 2.0, 0.16, 0.0, 'tiers' => [[200_000, 2.0, 4.0, 0.32, 0.0]]],
        'spacexai/grok-4.20-non-reasoning-beta' => ['Grok 4.20 Beta Non-Reasoning', 2_000_000, 2_000_000, false, true, 1.25, 2.5, 0.2, 0.0, 'tiers' => [[200_000, 2.5, 5.0, 0.4, 0.0]]],
        'spacexai/grok-4.20-reasoning' => ['Grok 4.20 Reasoning', 2_000_000, 2_000_000, true, true, 1.25, 2.5, 0.2, 0.0, 'tiers' => [[200_000, 2.5, 5.0, 0.4, 0.0]]],
        'spacexai/grok-4.20-reasoning-batch' => ['Grok 4.20 Reasoning (Batch)', 2_000_000, 2_000_000, true, true, 1.0, 2.0, 0.16, 0.0, 'tiers' => [[200_000, 2.0, 4.0, 0.32, 0.0]]],
        'spacexai/grok-4.20-reasoning-beta' => ['Grok 4.20 Beta Reasoning', 2_000_000, 2_000_000, true, true, 1.25, 2.5, 0.2, 0.0, 'tiers' => [[200_000, 2.5, 5.0, 0.4, 0.0]]],
        'spacexai/grok-4.3' => ['Grok 4.3', 1_000_000, 1_000_000, true, true, 1.25, 2.5, 0.2, 0.0, 'tiers' => [[200_000, 2.5, 5.0, 0.4, 0.0]]],
        'spacexai/grok-4.3-batch' => ['Grok 4.3 (Batch)', 1_000_000, 1_000_000, true, true, 1.0, 2.0, 0.16, 0.0, 'tiers' => [[200_000, 2.0, 4.0, 0.32, 0.0]]],
        'spacexai/grok-4.5' => ['Grok 4.5', 500_000, 500_000, true, true, 2.0, 6.0, 0.3, 0.0, 'tiers' => [[200_000, 4.0, 12.0, 0.6, 0.0]]],
        'spacexai/grok-4.6' => ['Grok 4.6', 500_000, 500_000, true, true, 2.0, 6.0, 0.5, 0.0, 'tiers' => [[200_000, 4.0, 12.0, 1.0, 0.0]]],
        'spacexai/grok-4.7' => ['Grok 4.7', 500_000, 500_000, true, true, 2.0, 6.0, 0.5, 0.0, 'tiers' => [[200_000, 4.0, 12.0, 1.0, 0.0]]],
        'spacexai/grok-voice-3.0' => ['Grok Voice 3.0', 4_096, 4_096, true, false, 0.0, 0.0, 0.0, 0.0],
        'stealth/glyph-cluster' => ['Glyph Cluster', 256_000, 256_000, true, false, 0.0, 0.0, 0.0, 0.0],
        'stepfun/step-3.7-flash' => ['Step 3.7 Flash', 256_000, 256_000, true, true, 0.2, 1.15, 0.04, 0.0],
        'stepfun/step-5' => ['Step 5', 1_000_000, 64_000, true, true, 1.0, 2.7, 0.1, 0.0],
        'stepfun/step-5-preview' => ['Step 5 Preview', 1_000_000, 1_000_000, true, true, 1.0, 2.7, 0.1, 0.0],
        'subquadratic/subq-savant-1.4' => ['SubQ Savant 1.4', 4_194_304, 4_194_304, true, true, 0.05, 0.25, 0.005, 0.0],
        'subquadratic/subq-savant-1.5' => ['SubQ Savant 1.5', 4_194_304, 4_194_304, true, true, 0.05, 0.25, 0.005, 0.0],
        'tencent/hy3' => ['Tencent Hy3', 262_144, 262_144, true, false, 0.14, 0.58, 0.035, 0.0],
        'tencent/hy4' => ['Tencent Hy4', 1_048_576, 131_072, true, true, 0.834, 2.501, 0.042, 0.0],
        'tencent/hy4-flash' => ['Hy4 Flash', 262_144, 64_000, true, true, 0.07, 0.281, 0.003, 0.0],
        'tencent/hy4-preview' => ['Tencent Hy4 Preview', 1_024_000, 64_000, true, false, 0.834, 2.501, 0.042, 0.0],
        'tencent/hy4.1-flash' => ['Tencent Hy4.1 Flash', 1_048_576, 131_072, true, true, 0.056, 0.2248, 0.0024, 0.0],
        'thinkingmachines/inkling-2-mini' => ['Inkling 2 Mini', 1_048_576, 1_000_000, true, true, 0.075, 0.3, 0.015, 0.0],
        'thinkingmachines/inkling-2-small' => ['Inkling 2 Small', 1_048_576, 131_072, true, true, 0.3, 1.0, 0.03, 0.0],
        'thinkingmachines/inkling-small' => ['Inkling Small', 1_000_000, 1_000_000, true, true, 0.45, 1.2, 0.1, 0.0],
        'upstage/solar-mini-4.5' => ['Solar Mini 4.5', 524_288, 131_072, true, false, 0.03, 0.12, 0.003, 0.0],
        'upstage/solar-pro-4' => ['Solar Pro 4', 524_288, 131_072, true, false, 0.15, 0.6, 0.03, 0.0],
        'vercel/auto' => ['Auto', 872_000, 128_000, true, true, 0.0, 0.0, 0.0, 0.0],
        'xiaomi/mimo-v2.6-flash' => ['MiMo V2.6 Flash', 1_048_576, 131_072, true, true, 0.14, 0.28, 0.0028, 0.0],
        'xiaomi/mimo-v2.6-pro' => ['MiMo V2.6 Pro', 1_048_576, 131_072, true, true, 0.435, 0.87, 0.0036, 0.0],
        'xiaomi/mimo-v2.6-pro-ultraspeed' => ['MiMo V2.6 Pro UltraSpeed', 1_048_576, 131_072, true, true, 4.35, 8.7, 0.036, 0.0],
        'zai/glm-4.5' => ['GLM 4.5', 128_000, 96_000, true, false, 0.6, 2.2, 0.11, 0.0],
        'zai/glm-4.5-air' => ['GLM 4.5 Air', 128_000, 96_000, true, false, 0.2, 1.1, 0.03, 0.0],
        'zai/glm-4.5v' => ['GLM 4.5V', 66_000, 16_000, true, true, 0.6, 1.8, 0.11, 0.0],
        'zai/glm-4.6' => ['GLM 4.6', 200_000, 96_000, true, false, 0.6, 2.2, 0.11, 0.0],
        'zai/glm-4.7' => ['GLM 4.7', 200_000, 120_000, true, false, 0.6, 2.2, 0.0, 0.0],
        'zai/glm-4.7-flash' => ['GLM 4.7 Flash', 200_000, 131_000, true, false, 0.07, 0.4, 0.0, 0.0],
        'zai/glm-4.7-flashx' => ['GLM 4.7 FlashX', 200_000, 128_000, true, false, 0.06, 0.4, 0.01, 0.0],
        'zai/glm-5' => ['GLM 5', 202_800, 131_100, true, false, 1.0, 3.2, 0.0, 0.0],
        'zai/glm-5-turbo' => ['GLM 5 Turbo', 202_800, 131_100, true, false, 1.2, 4.0, 0.24, 0.0],
        'zai/glm-5.1' => ['GLM 5.1', 202_800, 64_000, true, false, 1.4, 4.4, 0.26, 0.0],
        'zai/glm-5.2' => ['GLM 5.2', 1_000_000, 128_000, true, false, 1.4, 4.4, 0.14, 0.0],
        'zai/glm-5.2-fast' => ['GLM 5.2 Fast', 1_000_000, 128_000, true, false, 2.8, 8.8, 0.56, 0.0],
        'zai/glm-5.3' => ['GLM 5.3', 1_000_000, 131_072, true, false, 1.4, 4.4, 0.14, 0.0],
        'zai/glm-5.3-fast' => ['GLM 5.3 Fast', 1_048_576, 262_144, true, false, 2.1, 6.6, 0.21, 0.0],
        'zai/glm-5.3-flash' => ['GLM 5.3 Flash', 1_000_000, 131_000, true, true, 0.15, 0.5, 0.03, 0.0],
        'zai/glm-5.3-flashx' => ['GLM 5.3 FlashX', 1_000_000, 131_072, true, true, 0.37, 1.25, 0.075, 0.0],
        'zai/glm-5.3-flashx-legal' => ['GLM 5.3 FlashX Legal', 1_000_000, 131_072, true, true, 0.37, 1.25, 0.075, 0.0],
        'zai/glm-5.4' => ['GLM 5.4', 1_048_576, 262_144, true, true, 1.4, 4.4, 0.18, 0.0],
        'zai/glm-5v-turbo' => ['GLM 5V Turbo', 200_000, 128_000, true, true, 1.2, 4.0, 0.24, 0.0],
        // <<< generated
    ];

    /**
     * Xiaomi MiMo: "Built-in `xiaomi` targets the API billing endpoint (single stable URL, keys from
     * platform.xiaomimimo.com). The three `xiaomi-token-plan-*` providers cover prepaid Token Plan
     * endpoints in cn / ams / sgp." Deprecated models left out.
     *
     * @var array<string, array<int|string, mixed>>
     */
    private const array XIAOMI_MODELS = [
        // >>> generated from models.dev — rewritten by scripts/generate-models.php
        'mimo-v2.6-flash' => ['MiMo-V2.6-Flash', 1_048_576, 131_072, true, true, 0.14, 0.28, 0.0028, 0.0, 'thinkingLevelMap' => ['off' => 'off', 'minimal' => null, 'low' => null, 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'mimo-v2.6-pro' => ['MiMo-V2.6-Pro', 1_048_576, 131_072, true, true, 0.435, 0.87, 0.0036, 0.0, 'thinkingLevelMap' => ['off' => 'off', 'minimal' => null, 'low' => null, 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'mimo-v2.6-pro-ultraspeed' => ['MiMo-V2.6-Pro-UltraSpeed', 1_048_576, 131_072, true, true, 4.35, 8.7, 0.036, 0.0, 'thinkingLevelMap' => ['off' => 'off', 'minimal' => null, 'low' => null, 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => null]],
        // <<< generated
    ];

    /** @var array<string, array<int|string, mixed>> */
    private const array XIAOMI_TOKEN_PLAN_AMS_MODELS = [
        // >>> generated from models.dev — rewritten by scripts/generate-models.php
        'mimo-v2.6-flash' => ['MiMo-V2.6-Flash', 1_048_576, 131_072, true, true, 0.0, 0.0, 0.0, 0.0, 'thinkingLevelMap' => ['off' => 'off', 'minimal' => null, 'low' => null, 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'mimo-v2.6-pro' => ['MiMo-V2.6-Pro', 1_048_576, 131_072, true, true, 0.0, 0.0, 0.0, 0.0, 'thinkingLevelMap' => ['off' => 'off', 'minimal' => null, 'low' => null, 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'mimo-v2.6-pro-ultraspeed' => ['MiMo-V2.6-Pro-UltraSpeed', 1_048_576, 131_072, true, true, 0.0, 0.0, 0.0, 0.0, 'thinkingLevelMap' => ['off' => 'off', 'minimal' => null, 'low' => null, 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => null]],
        // <<< generated
    ];

    /** @var array<string, array<int|string, mixed>> */
    private const array XIAOMI_TOKEN_PLAN_CN_MODELS = [
        // >>> generated from models.dev — rewritten by scripts/generate-models.php
        'mimo-v2.6-flash' => ['MiMo-V2.6-Flash', 1_048_576, 131_072, true, true, 0.0, 0.0, 0.0, 0.0, 'thinkingLevelMap' => ['off' => 'off', 'minimal' => null, 'low' => null, 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'mimo-v2.6-pro' => ['MiMo-V2.6-Pro', 1_048_576, 131_072, true, true, 0.0, 0.0, 0.0, 0.0, 'thinkingLevelMap' => ['off' => 'off', 'minimal' => null, 'low' => null, 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'mimo-v2.6-pro-ultraspeed' => ['MiMo-V2.6-Pro-UltraSpeed', 1_048_576, 131_072, true, true, 0.0, 0.0, 0.0, 0.0, 'thinkingLevelMap' => ['off' => 'off', 'minimal' => null, 'low' => null, 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => null]],
        // <<< generated
    ];

    /** @var array<string, array<int|string, mixed>> */
    private const array XIAOMI_TOKEN_PLAN_SGP_MODELS = [
        // >>> generated from models.dev — rewritten by scripts/generate-models.php
        'mimo-v2.6-flash' => ['MiMo-V2.6-Flash', 1_048_576, 131_072, true, true, 0.0, 0.0, 0.0, 0.0, 'thinkingLevelMap' => ['off' => 'off', 'minimal' => null, 'low' => null, 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'mimo-v2.6-pro' => ['MiMo-V2.6-Pro', 1_048_576, 131_072, true, true, 0.0, 0.0, 0.0, 0.0, 'thinkingLevelMap' => ['off' => 'off', 'minimal' => null, 'low' => null, 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => null]],
        'mimo-v2.6-pro-ultraspeed' => ['MiMo-V2.6-Pro-UltraSpeed', 1_048_576, 131_072, true, true, 0.0, 0.0, 0.0, 0.0, 'thinkingLevelMap' => ['off' => 'off', 'minimal' => null, 'low' => null, 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => null]],
        // <<< generated
    ];

    /**
     * Z.ai's China Coding Plan (`open.bigmodel.cn`): `processZaiModels()`' second variant, models.dev's
     * `zhipuai-coding-plan` priced from `zai`'s entry where it lists the model — the same processing as
     * `ZAI_MODELS`.
     *
     * @var array<string, array<int|string, mixed>>
     */
    private const array ZAI_CODING_CN_MODELS = [
        // >>> generated from models.dev — rewritten by scripts/generate-models.php
        'glm-5.3' => ['GLM-5.3', 1_000_000, 131_072, true, false, 1.4, 4.4, 0.26, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max'], 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'glm-5.3-flash' => ['GLM-5.3-Flash', 1_000_000, 131_072, true, true, 0.15, 0.5, 0.03, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max'], 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        'glm-5.4' => ['GLM-5.4', 1_000_000, 131_072, true, true, 1.4, 4.4, 0.26, 0.0, 'thinkingLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max'], 'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max']],
        // <<< generated
    ];

    /**
     * xAI's own, on the Responses API — upstream's `xaiProvider()` serves `openAIResponsesApi()` and
     * its generator writes `api: "openai-responses"`, `baseUrl: "https://api.x.ai/v1"` and
     * `XAI_RESPONSES_COMPAT` on every row. models.dev's efforts apply (`supportsDirectReasoningEffort()`
     * is true for every Responses model), and a row without them gets `{off: null, minimal: null}`
     * from `applyThinkingLevelMetadata()` ("xAI models without verified effort options must not send
     * the undocumented "none"/"minimal" efforts"). pig used to send these to Chat Completions.
     *
     * @param array<string, Model> $models
     */
    private static function addXaiModels(array &$models): void
    {
        foreach (self::XAI_MODELS as $id => $row) {
            [$name, $window, $maxTokens, $reasoning, $images, $in, $out, $read, $write] = $row;
            $input = $images ? ['text', 'image'] : ['text'];
            $models['xai/' . $id] = new Model(
                $id,
                $name,
                Api::OpenAiResponses,
                'xai',
                self::XAI_BASE_URL,
                $window,
                $maxTokens,
                $reasoning,
                $input,
                self::pricing($in, $out, $read, $write, $row['tiers'] ?? []),
                compat: self::responsesCompat('xai', $id, new OpenAiCompat(...self::XAI_RESPONSES_COMPAT)),
                thinkingLevelMap: self::thinkingLevelMap('xai', Api::OpenAiResponses, $id, effortLevelMap: $row['effortLevelMap'] ?? null),
                inputLimits: Models::inputLimits('xai', $input, $window),
            );
        }
    }

    /**
     * Mistral's own API. Upstream writes no `compat` on these (`MistralConversationsCompat` has only
     * `supportsMidConvoSystemMessages`, which no built-in sets) and records no `reasoning_options`,
     * so the row's own map is the whole of it.
     *
     * @param array<string, Model> $models
     */
    private static function addMistralModels(array &$models): void
    {
        foreach (self::MISTRAL_MODELS as $id => $row) {
            [$name, $window, $maxTokens, $reasoning, $images, $in, $out, $read, $write] = $row;
            $input = $images ? ['text', 'image'] : ['text'];
            $models['mistral/' . $id] = new Model(
                $id,
                $name,
                Api::MistralConversations,
                'mistral',
                self::MISTRAL_BASE_URL,
                $window,
                $maxTokens,
                $reasoning,
                $input,
                self::pricing($in, $out, $read, $write, $row['tiers'] ?? []),
                thinkingLevelMap: self::thinkingLevelMap('mistral', Api::MistralConversations, $id, $row['thinkingLevelMap'] ?? []),
                inputLimits: Models::inputLimits('mistral', $input, $window),
            );
        }
    }

    /**
     * `CATALOGUE_PROVIDERS`' tables, each row through the metadata passes upstream's generator runs on
     * every model (`generateModels()`' last loop), in its order: the provider's own compat
     * (`catalogueCompat()`, what the generator's processing of that provider wrote), then
     * `applyOpenAICompletionsCompatMetadata()` (`completionsCompat()`), the Anthropic compat arm and
     * `applyThinkingLevelMetadata()`'s two compat keys (`AnthropicMessagesCompat::forBuiltIn()`),
     * `applyModelsDevReasoningOptionMetadata()` gated by `supportsDirectReasoningEffort()` — on the
     * compat the model had *before* the thinking metadata, which is when upstream asks, so a Claude that
     * thinks adaptively only by its id takes no efforts from models.dev — the level-map rules
     * (`thinkingLevelMap()`), the grammar-tool and transcript passes, and `applyImageInputMetadata()`.
     *
     * @param array<string, Model> $models
     */
    private static function addCatalogueModels(array &$models): void
    {
        foreach (self::CATALOGUE_PROVIDERS as $provider => [$table]) {
            foreach ($table as $id => $row) {
                $models[$provider . '/' . $id] = self::catalogueModel($provider, $id, $row);
            }
        }
    }

    /**
     * One row of `CATALOGUE_PROVIDERS` as the model upstream's generator makes of it — see
     * `addCatalogueModels()`.
     *
     * @param array<int|string, mixed> $row
     */
    private static function catalogueModel(string $provider, string $id, array $row): Model
    {
        $baseUrls = self::CATALOGUE_PROVIDERS[$provider][1];
        $cells = array_values(array_filter($row, is_int(...), ARRAY_FILTER_USE_KEY));
        $api = $cells[1] instanceof Api ? $cells[1] : Api::from((string) array_key_first($baseUrls));

        if ($cells[1] instanceof Api) {
            array_splice($cells, 1, 1);
        }

        [$name, $window, $maxTokens, $reasoning, $images, $in, $out, $read, $write] = $cells;
        $baseUrl = $baseUrls[$api->value];
        $input = $images ? ['text', 'image'] : ['text'];
        $own = self::catalogueCompat($provider, $api, $id, $reasoning, $row);
        $compat = match ($api) {
            Api::OpenAiCompletions => self::completionsCompat($provider, $baseUrl, $id, $own instanceof OpenAiCompat ? $own : null),
            Api::AnthropicMessages => AnthropicMessagesCompat::forBuiltIn($provider, $id, $own instanceof AnthropicMessagesCompat ? $own : null),
            Api::OpenAiResponses => self::responsesCompat($provider, $id, $own instanceof OpenAiCompat ? $own : null),
            Api::GoogleGenerativeAi, Api::GoogleInteractions => null,
        };
        $direct = self::supportsDirectReasoningEffort($api, $provider, $baseUrl, $id, $api === Api::AnthropicMessages ? $own : $compat);

        return new Model(
            $id,
            $name,
            $api,
            $provider,
            $baseUrl,
            $window,
            $maxTokens,
            $reasoning,
            $input,
            self::pricing($in, $out, $read, $write, $row['tiers'] ?? []),
            $provider === 'nvidia' ? self::NVIDIA_HEADERS : [],
            $compat,
            thinkingLevelMap: self::thinkingLevelMap(
                $provider,
                $api,
                $id,
                $row['thinkingLevelMap'] ?? [],
                effortLevelMap: $direct ? ($row['effortLevelMap'] ?? null) : null,
                reasoning: $reasoning,
                supportsToggle: ($row['supportsToggle'] ?? false) === true,
                forceAdaptiveThinking: $compat instanceof AnthropicMessagesCompat && $compat->forceAdaptiveThinking === true,
                noThinkingToggle: ($row['noThinkingToggle'] ?? false) === true,
            ),
            inputLimits: Models::inputLimits($provider, $input, $window),
        );
    }

    /**
     * What upstream's generator writes into a model's `compat` before its metadata passes: the
     * provider's own processing (`processBasetenModels()`, `processFireworksModels()`, the OpenCode,
     * Moonshot, Kimi, Xiaomi and Token Plan arms of `loadModelsDevData()`, `fetchAiGatewayModels()`,
     * the hand-written DeepSeek rows, Ant Ling's), then `generateModels()`' two compat loops — the
     * temporary override for OpenRouter's Kimi K2.6 and the DeepSeek V4 one: "a Chat Completions
     * `deepseek-v4…` outside the Token Plans gets DeepSeek's compat, OpenRouter and OpenCode only its
     * `requiresReasoningContentOnAssistantMessages`" (`preservesNativeReasoningEffort`).
     *
     * @param array<int|string, mixed> $row
     */
    private static function catalogueCompat(string $provider, Api $api, string $id, bool $reasoning, array $row): OpenAiCompat|AnthropicMessagesCompat|null
    {
        $own = match ($provider) {
            // Upstream's Ant Ling compat (#11800): the `deepseek` format, "which sends `thinking: { type }`".
            'ant-ling' => new OpenAiCompat(
                store: false,
                developerRole: false,
                reasoningEffort: false,
                maxTokensField: 'max_tokens',
                thinkingFormat: 'deepseek',
                supportsLongCacheRetention: false,
            ),
            'baseten' => self::basetenCompat($id, $row),
            // The Workers AI arm of `loadModelsDevData()` writes `{sendSessionAffinityHeaders: true}` on
            // every row; the gateway's on its `anthropic/…` and `workers-ai/…` rows — "Gateway
            // passthroughs forward session affinity headers to upstreams that use them for
            // cache/routing affinity" — and nothing on its OpenAI ones.
            'cloudflare-workers-ai' => new OpenAiCompat(
                nonNullAssistantContent: in_array($id, self::CLOUDFLARE_WORKERS_AI_NON_NULL_ASSISTANT_CONTENT_MODELS, true) ? true : null,
                sendSessionAffinityHeaders: true,
            ),
            'cloudflare-ai-gateway' => match ($api) {
                Api::AnthropicMessages => new AnthropicMessagesCompat(sendSessionAffinityHeaders: true),
                Api::OpenAiCompletions => new OpenAiCompat(sendSessionAffinityHeaders: true),
                default => null,
            },
            // `deepseekCompat`.
            'deepseek' => new OpenAiCompat(reasoningContentOnAssistantMessages: true, thinkingFormat: 'deepseek'),
            'fireworks' => self::fireworksCompat($api, $id, $row),
            'google-ai-ultra' => null,
            'huggingface' => new OpenAiCompat(developerRole: false),
            // `KIMI_OPENAI_COMPAT`, and `KIMI_K3_OPENAI_COMPAT` for the K3-style models: "Models whose
            // https://api.kimi.com/coding/v1/models entry reports effort levels and dynamic tool
            // loading (tools declared in later system messages). Highspeed reports neither and
            // rejects tool-bearing system messages with a 400." "All models accept system text after
            // the conversation starts."
            // Which ones are K3-style is now read off the row: "K3-style models report effort levels
            // and dynamic tool loading … models.dev mirrors the effort levels" — an id list missed
            // K3.1 Pro and its Highspeed, which went out with K2's settings.
            'kimi-coding' => self::kimiCodingCompat(isset($row['effortLevelMap'])),
            'meta' => null,
            // A row with models.dev effort levels takes adaptive thinking with `output_config.effort`
            // (upstream #11121: MiniMax-M3.1-Flash rejects `thinking.type: "disabled"`).
            'minimax', 'minimax-cn' => isset($row['thinkingLevelMap']) ? new AnthropicMessagesCompat(forceAdaptiveThinking: true) : null,
            // `moonshotCompat`, and Kimi K3's: `requiresReasoningContentOnAssistantMessages`, the
            // `openai` format, `supportsReasoningEffort`.
            'moonshotai', 'moonshotai-cn' => new OpenAiCompat(
                store: false,
                developerRole: false,
                reasoningEffort: self::isKimiK3FamilyId($id),
                maxTokensField: 'max_tokens',
                reasoningContentOnAssistantMessages: self::isKimiK3FamilyId($id) ? true : null,
                strictMode: false,
                thinkingFormat: self::isKimiK3FamilyId($id) ? 'openai' : 'deepseek',
            ),
            // `NVIDIA_OPENAI_COMPAT`.
            'nvidia' => new OpenAiCompat(
                store: false,
                developerRole: false,
                reasoningEffort: false,
                maxTokensField: 'max_tokens',
                strictMode: false,
                supportsLongCacheRetention: false,
            ),
            'opencode', 'opencode-go' => self::opencodeCompat($provider, $api, $id, $row),
            // "Keep selected OpenRouter model metadata stable until upstream settles."
            'openrouter' => str_starts_with($id, 'moonshotai/kimi-k2.6')
                ? new OpenAiCompat(developerRole: false, reasoningContentOnAssistantMessages: true)
                : null,
            // `qwenTokenPlanCompat`, without `supportsReasoningEffort` for a model with no level map.
            'qwen-token-plan', 'qwen-token-plan-cn', 'qwen-token-plan-individual', 'qwen-token-plan-individual-cn' => new OpenAiCompat(
                store: false,
                developerRole: false,
                reasoningEffort: isset($row['thinkingLevelMap']),
                thinkingFormat: 'qwen',
            ),
            'together' => self::togetherCompat($id, $reasoning),
            'vercel-ai-gateway' => new AnthropicMessagesCompat(allowEmptySignature: true),
            // `xiaomiCompat`.
            'xiaomi', 'xiaomi-token-plan-ams', 'xiaomi-token-plan-cn', 'xiaomi-token-plan-sgp' => new OpenAiCompat(
                // "MiMo Chat Completions only documents thinking.type enabled/disabled and rejects
                // some reasoning_effort values (e.g. "minimal")" (upstream #10818).
                reasoningEffort: false,
                reasoningContentOnAssistantMessages: true,
                thinkingFormat: 'deepseek',
            ),
            'zai-coding-cn' => self::zaiCompat($id, isset($row['thinkingLevelMap'])),
        };

        if ($api === Api::OpenAiCompletions && str_contains($id, 'deepseek-v4') && !in_array($provider, self::QWEN_TOKEN_PLAN_PROVIDER_IDS, true)) {
            $own = self::overlaid(
                $own instanceof OpenAiCompat ? $own : new OpenAiCompat(),
                $provider === 'openrouter' || $provider === 'opencode'
                    ? new OpenAiCompat(reasoningContentOnAssistantMessages: true)
                    : new OpenAiCompat(reasoningContentOnAssistantMessages: true, thinkingFormat: 'deepseek'),
            );
        }

        return $own;
    }

    /**
     * Upstream's generator `getTogetherCompat()`: `TOGETHER_BASE_COMPAT` for a model that does not
     * reason, `openai` effort for gpt-oss, Together's toggle plus effort for DeepSeek
     * V4 Pro, Together's toggle for the rest.
     */
    private static function togetherCompat(string $id, bool $reasoning): OpenAiCompat
    {
        $effort = $reasoning && in_array($id, self::TOGETHER_REASONING_EFFORT_MODELS, true);
        $toggleEffort = $reasoning && in_array($id, self::TOGETHER_TOGGLE_REASONING_EFFORT_MODELS, true);
        $toggle = $reasoning && !$effort;

        return new OpenAiCompat(
            store: false,
            developerRole: false,
            reasoningEffort: $effort || $toggleEffort,
            maxTokensField: 'max_tokens',
            strictMode: false,
            thinkingFormat: $effort ? 'openai' : ($toggle ? 'together' : null),
            supportsLongCacheRetention: false,
        );
    }

    /**
     * `processBasetenModels()`' four compats, by whether models.dev lists a toggle and an effort for the
     * model — both for the two GLM-5.2 endpoints whatever it lists. "Baseten automatic prompt caching
     * needs session affinity so related requests land on the same replica."
     *
     * @param array<int|string, mixed> $row
     */
    private static function basetenCompat(string $id, array $row): OpenAiCompat
    {
        $isGlm52 = $id === 'zai-org/GLM-5.2' || $id === 'zai-org/GLM-5.2-Fast';
        $toggle = ($row['supportsToggle'] ?? false) === true || $isGlm52;
        $effort = ($row['supportsEffort'] ?? false) === true || $isGlm52;

        return new OpenAiCompat(
            store: false,
            developerRole: false,
            reasoningEffort: $effort,
            maxTokensField: 'max_tokens',
            strictMode: true,
            thinkingFormat: $toggle ? 'baseten' : ($effort ? 'openai' : null),
            chatTemplateArgs: $toggle ? ['enable_thinking' => ['$var' => 'thinking.enabled']] : null,
            supportsLongCacheRetention: false,
            sendSessionAffinityHeaders: true,
            supportsUsageInStreaming: true,
        );
    }

    /**
     * `processFireworksModels()`' compats: on the Messages API "Fireworks prompt caching uses automatic
     * prefix matching + session affinity … cache_control on tools and eager_input_streaming are not
     * supported", with adaptive thinking where models.dev lists an effort or the fallback list names
     * the model; on Chat Completions the GLM compat, and
     * Kimi K3's with `requiresReasoningContentOnAssistantMessages` and the `openai` format.
     *
     * @param array<int|string, mixed> $row
     */
    private static function fireworksCompat(Api $api, string $id, array $row): OpenAiCompat|AnthropicMessagesCompat
    {
        if ($api === Api::AnthropicMessages) {
            return new AnthropicMessagesCompat(
                // "Use adaptive thinking for cataloged effort controls, with verified fallbacks where
                // models.dev is incomplete. New models need no allowlist entry."
                forceAdaptiveThinking: ($row['supportsEffort'] ?? false) === true || in_array($id, self::FIREWORKS_ADAPTIVE_THINKING_FALLBACK_MODELS, true) ? true : null,
                supportsEagerToolInputStreaming: false,
                supportsLongCacheRetention: false,
                sendSessionAffinityHeaders: true,
                supportsCacheControlOnTools: false,
                allowEmptySignature: true,
            );
        }

        $kimiK3 = str_contains($id, 'kimi-k3');

        return new OpenAiCompat(
            store: false,
            developerRole: false,
            reasoningContentOnAssistantMessages: $kimiK3 ? true : null,
            thinkingFormat: $kimiK3 ? 'openai' : null,
            supportsLongCacheRetention: false,
            sendSessionAffinityHeaders: true,
        );
    }

    /**
     * The OpenCode arm of `loadModelsDevData()`: `openai-nosession` session affinity on the Responses
     * API, Anthropic's cache control for an `@ai-sdk/alibaba` model, OpenCode Zen's Grok Build without
     * `supportsReasoningEffort`, Kimi K2.6's DeepSeek-style thinking ("accepts Anthropic-style thinking
     * objects and rejects string thinking values or combined reasoning_effort"), OpenCode Go's Qwen
     * 3.5/3.6 Plus with `enable_thinking` ("Qwen/DashScope uses enable_thinking at the top level"), and on
     * Chat Completions `max_tokens` and the long-retention list.
     *
     * @param array<int|string, mixed> $row
     */
    private static function opencodeCompat(string $provider, Api $api, string $id, array $row): ?OpenAiCompat
    {
        if ($api === Api::AnthropicMessages || $api === Api::GoogleGenerativeAi) {
            return null;
        }

        $kimiK26 = $id === 'kimi-k2.6';
        $qwenPlus = $provider === 'opencode-go' && ($id === 'qwen3.5-plus' || $id === 'qwen3.6-plus');
        $completions = $api === Api::OpenAiCompletions;

        return new OpenAiCompat(
            reasoningEffort: ($provider === 'opencode' && $id === 'grok-build-0.1') || $kimiK26 ? false : null,
            maxTokensField: $completions ? 'max_tokens' : null,
            thinkingFormat: $kimiK26 ? 'deepseek' : ($qwenPlus ? 'qwen' : null),
            sessionAffinityFormat: $api === Api::OpenAiResponses ? 'openai-nosession' : null,
            supportsLongCacheRetention: $completions && in_array("{$provider}:{$id}", self::OPENCODE_OPENAI_COMPLETIONS_LONG_CACHE_RETENTION_UNSUPPORTED_MODELS, true) ? false : null,
            cacheControlFormat: is_string($row['cacheControlFormat'] ?? null) ? $row['cacheControlFormat'] : null,
        );
    }

    /**
     * Upstream's `isKimiK3FamilyId()`: "Kimi K3 and its point releases (kimi-k3.1-pro,
     * kimi-k3.1-pro-highspeed) share K3's request format."
     */
    public static function isKimiK3FamilyId(string $id): bool
    {
        return preg_match('/^kimi-k3(?:\.\d+)?(?:-|$)/', $id) === 1;
    }

    /** Upstream's generator compat for a Kimi For Coding model (`createKimiCodingModels()`). */
    private static function kimiCodingCompat(bool $k3Style): OpenAiCompat
    {
        return new OpenAiCompat(
            store: false,
            developerRole: false,
            reasoningEffort: $k3Style,
            maxTokensField: 'max_tokens',
            reasoningContentOnAssistantMessages: $k3Style ? true : null,
            strictMode: false,
            thinkingFormat: $k3Style ? 'openai' : 'deepseek',
            supportsMidConvoSystemMessages: true,
            supportsMidConvoToolAdditions: $k3Style ? true : null,
        );
    }

    /**
     * A built-in Chat Completions model's compat: upstream's generator `applyOpenAICompletionsCompatMetadata()`
     * — what `detectedCompletionsCompat()` finds that differs from the runtime defaults, with the
     * model's own compat laid over it — then `applyOpenAICompletionsTranscriptMetadata()`: "Moonshot
     * Kimi K2.6/K2.7 accept system text after the conversation starts but reject tool-bearing system
     * messages. Kimi K3 accepts both forms; Fireworks and OpenCode pass its tool-bearing form through.
     * … DeepSeek V4 Pro and OpenAI models behind OpenRouter also accept plain system text in place."
     * Null when nothing is left, as upstream deletes an empty `compat`.
     */
    private static function completionsCompat(string $provider, string $baseUrl, string $id, ?OpenAiCompat $own): ?OpenAiCompat
    {
        $compat = self::overlaid(self::detectedCompletionsCompat($provider, $baseUrl, $id), $own);

        $kimiK3 = (str_starts_with($provider, 'moonshot') && self::isKimiK3FamilyId($id))
            || ($provider === 'fireworks' && str_contains($id, 'kimi-k3'))
            || (($provider === 'opencode' || $provider === 'opencode-go') && self::isKimiK3FamilyId($id));
        $textOnly = (str_starts_with($provider, 'moonshot') && in_array($id, ['kimi-k2.6', 'kimi-k2.7-code', 'kimi-k2.7-code-highspeed'], true))
            || ($provider === 'deepseek' && $id === 'deepseek-v4-pro')
            || ($provider === 'openrouter' && str_starts_with($id, 'openai/') && in_array(substr($id, strlen('openai/')), self::OPENAI_MID_CONVO_SYSTEM_MESSAGE_MODEL_IDS, true));

        if ($kimiK3 || $textOnly) {
            $compat = self::overlaid($compat, new OpenAiCompat(
                supportsMidConvoSystemMessages: true,
                supportsMidConvoToolAdditions: $kimiK3 ? true : null,
            ));
        }

        return array_filter(get_object_vars($compat), static fn (mixed $value): bool => $value !== null) === [] ? null : $compat;
    }

    /**
     * Upstream's generator `detectOpenAICompletionsCompat()` through `openAICompletionsCompatDelta()`:
     * the keys whose detected value is not `OPENAI_COMPLETIONS_DEFAULT_COMPAT`'s, every other key null.
     *
     * Not `OpenAiCompat::detect()`, which is the runtime `detectCompat()`: the generator's copy differs
     * in two places, both copied — `supportsStrictMode` is "built-in behavior as explicit metadata
     * against the conservative runtime default" (true but for Moonshot, Together, Cloudflare's gateway,
     * NVIDIA and Cerebras), and OpenRouter's `~anthropic/` aliases get Anthropic's cache
     * control too (`/^~?anthropic\//`). Its `sessionAffinityFormat` is not detected at all.
     */
    private static function detectedCompletionsCompat(string $provider, string $baseUrl, string $id): OpenAiCompat
    {
        $isZai = $provider === 'zai' || $provider === 'zai-coding-cn' || str_contains($baseUrl, 'api.z.ai') || str_contains($baseUrl, 'open.bigmodel.cn');
        $isTogether = $provider === 'together' || str_contains($baseUrl, 'api.together.ai') || str_contains($baseUrl, 'api.together.xyz');
        $isMoonshot = $provider === 'moonshotai' || $provider === 'moonshotai-cn' || str_contains($baseUrl, 'api.moonshot.');
        $isOpenRouter = $provider === 'openrouter' || str_contains($baseUrl, 'openrouter.ai');
        $isCloudflareWorkersAi = $provider === 'cloudflare-workers-ai' || str_contains($baseUrl, 'api.cloudflare.com');
        $isCloudflareAiGateway = $provider === 'cloudflare-ai-gateway' || str_contains($baseUrl, 'gateway.ai.cloudflare.com');
        $isNvidia = $provider === 'nvidia' || str_contains($baseUrl, 'integrate.api.nvidia.com');
        $isAntLing = $provider === 'ant-ling' || str_contains($baseUrl, 'api.ant-ling.com');
        $isCerebras = $provider === 'cerebras' || str_contains($baseUrl, 'cerebras.ai');
        $isDeepSeek = $provider === 'deepseek' || str_contains(strtolower($baseUrl), 'deepseek.com');

        $isNonStandard = $isNvidia
            || $isCerebras
            || $provider === 'xai'
            || str_contains($baseUrl, 'api.x.ai')
            || $isTogether
            || str_contains($baseUrl, 'chutes.ai')
            || $isDeepSeek
            || $isZai
            || $isMoonshot
            || $provider === 'opencode'
            || str_contains($baseUrl, 'opencode.ai')
            || $isCloudflareWorkersAi
            || $isCloudflareAiGateway
            || $isAntLing;
        $useMaxTokens = str_contains($baseUrl, 'chutes.ai')
            || $isDeepSeek
            || $isMoonshot
            || $isCloudflareAiGateway
            || $isTogether
            || $isNvidia
            || $isAntLing
            || $isZai;
        $isGrok = $provider === 'xai' || str_contains($baseUrl, 'api.x.ai');
        $isOpenRouterDeveloperRoleModel = $isOpenRouter && (str_starts_with($id, 'anthropic/') || str_starts_with($id, 'openai/'));
        $thinkingFormat = match (true) {
            // Upstream #11800: "Ant Ling endpoints are now detected as `deepseek`".
            $isDeepSeek || $isAntLing => 'deepseek',
            $isZai => 'zai',
            $isTogether => 'together',
            $isOpenRouter => 'openrouter',
            default => 'openai',
        };
        $supportsReasoningEffort = !$isGrok && !$isZai && !$isMoonshot && !$isTogether && !$isCloudflareAiGateway && !$isNvidia && !$isAntLing;
        $supportsLongCacheRetention = !($isTogether || $isCloudflareWorkersAi || $isCloudflareAiGateway || $isNvidia || $isAntLing);
        $supportsDeveloperRole = $isOpenRouterDeveloperRoleModel || (!$isNonStandard && !$isOpenRouter);

        // Each key only where it is not `OPENAI_COMPLETIONS_DEFAULT_COMPAT`'s value.
        return new OpenAiCompat(
            store: $isNonStandard ? false : null,
            developerRole: $supportsDeveloperRole ? null : false,
            reasoningEffort: $supportsReasoningEffort ? null : false,
            maxTokensField: $useMaxTokens ? 'max_tokens' : null,
            reasoningContentOnAssistantMessages: $isDeepSeek ? true : null,
            strictMode: !$isMoonshot && !$isTogether && !$isCloudflareAiGateway && !$isNvidia && !$isCerebras ? true : null,
            thinkingFormat: $thinkingFormat === 'openai' ? null : $thinkingFormat,
            supportsLongCacheRetention: $supportsLongCacheRetention ? null : false,
            sendSessionAffinityHeaders: $isOpenRouter ? true : null,
            cacheControlFormat: $provider === 'openrouter' && preg_match('#^~?anthropic/#', $id) === 1 ? 'anthropic' : null,
        );
    }

    /**
     * A built-in Responses model's compat beyond `openai`'s own: `applyStrictToolCompatMetadata()` for
     * Cloudflare's gateway, `applyOpenAIGrammarToolCompatMetadata()` (OpenCode and the gateway are among
     * `OPENAI_GRAMMAR_TOOL_PROVIDERS`), and `applyOpenAIResponsesTranscriptMetadata()`
     * for the proxies — "OpenCode Zen, OpenCode Go, and GitHub Copilot pass both those messages and
     * `additional_tools` items through to OpenAI unchanged".
     */
    private static function responsesCompat(string $provider, string $id, ?OpenAiCompat $own): ?OpenAiCompat
    {
        $compat = $own ?? new OpenAiCompat();

        // `applyStrictToolCompatMetadata()`: `supportsStrictMode` on the gateway's Responses rows as on
        // `openai`'s ("Cloudflare AI Gateway" is a documented passthrough of OpenAI's own).
        if ($provider === 'cloudflare-ai-gateway') {
            $compat = self::overlaid($compat, new OpenAiCompat(strictMode: true));
        }

        if (($provider === 'opencode' || $provider === 'cloudflare-ai-gateway') && self::isGrammarToolModel($id)) {
            $compat = self::overlaid($compat, new OpenAiCompat(grammarTools: true));
        }

        if (($provider === 'opencode' || $provider === 'opencode-go') && in_array($id, self::OPENAI_MID_CONVO_SYSTEM_MESSAGE_MODEL_IDS, true)) {
            $compat = self::overlaid($compat, new OpenAiCompat(
                supportsMidConvoSystemMessages: true,
                supportsAdditionalTools: in_array($id, self::OPENAI_TOOL_SEARCH_MODEL_IDS, true) ? true : null,
            ));
        }

        return array_filter(get_object_vars($compat), static fn (mixed $value): bool => $value !== null) === [] ? null : $compat;
    }

    /** `{...under, ...over}`: every key `$over` says, over `$under`'s. */
    private static function overlaid(OpenAiCompat $under, ?OpenAiCompat $over): OpenAiCompat
    {
        if ($over === null) {
            return $under;
        }

        return new OpenAiCompat(...[
            ...get_object_vars($under),
            ...array_filter(get_object_vars($over), static fn (mixed $value): bool => $value !== null),
        ]);
    }

    /**
     * What upstream's generator writes into a built-in model's `thinkingLevelMap`, merge for merge
     * and in its order (a later merge wins a key), over `$base` — the map a generated row already
     * carries (the `thinkingLevelMap` the generator builds for Google, Mistral and z.ai rows, with any
     * measured correction merged in, and a hand-added row's own):
     *
     * 1. the temporary 5.5 override in `generateModels()` — `anthropic/claude-opus-5-5`,
     *    `claude-sonnet-5-5`, `claude-haiku-5-5` and Copilot's `claude-opus-5.5` get
     *    `CLAUDE_55_THINKING_LEVELS`, `{minimal: null, low, medium, high, xhigh, max}`;
     * 2. (upstream #12429 dropped `{off: null}` on a `supportsMidConvoEffort` model, see the Claude arms);
     * 3. `applyThinkingLevelMetadata()`, every arm that can match a provider pig has:
     *    - a Responses or Azure Responses `gpt-5…` gets `{off: null}`; `GPT_6_MODEL_IDS` on the
     *      Responses, Azure Responses or Codex API get `{off: "none" | null, minimal: null, low,
     *      medium, high, xhigh, max}` (`GPT_6_NO_NONE_EFFORT_MODEL_IDS` reject `none`, so `off: null`);
     *    - a Copilot `gpt-5…` gets `{minimal: "low"}`;
     *    - `openai`'s Responses models in `OPENAI_RESPONSES_NONE_REASONING_MODELS` get `{off: "none"}`;
     *    - an xAI Responses model with no map yet gets `{off: null, minimal: null}`;
     *    - `supportsOpenAiXhigh()` ids — gpt-5.2/5.3/5.4/5.5/5.6, gpt-6 — get `{xhigh}` whatever their
     *      API, and `supportsOpenAiMax()` ones — gpt-5.6 and gpt-6 on one of the four OpenAI APIs —
     *      `{max}`;
     *    - `openai/gpt-5.5` gets `{minimal: null}`, a `…gpt-5.5-pro` `{off, minimal, low: null}`;
     *    - the Anthropic arms — `{max}` on Opus/Sonnet 4.6, `{xhigh, max}` on Opus 4.7/4.8/5, Sonnet 5
     *      and Haiku 5 and Fable 5, then `{off: null}` on a row whose Anthropic models.dev entry has no
     *      thinking toggle (`$noThinkingToggle`, the row's `noThinkingToggle`: "Such models reject
     *      `thinking: {type: "disabled"}` on every host (Opus 5.5, Sonnet 5.5, Fable 5.x)", #12429);
     *    - a Chat Completions `deepseek-v4…` with no map yet gets DeepSeek's V4 map — Azure's
     *      (`AZURE_DEEPSEEK_V4_THINKING_LEVEL_MAP`), OpenRouter's, Flash's, or the default;
     *    - an `openai-codex` model `supportsOpenAiXhigh()` names gets `{minimal: "low"}`;
     *    - Moonshot's Kimi K2.7 Code gets `{off: null}` ("always-thinking");
     *    - OpenRouter's Mercury 2 gets `{off: null}` ("instant mode … disables tool calling") and its
     *      GLM-5.2 `{xhigh}`;
     *    - the Fireworks arm: on the Messages API with adaptive thinking (`$forceAdaptiveThinking`, the
     *      compat as the arm finds it), Qwen Max's fallback map when it has none, `{off: "none"}` where
     *      models.dev lists a toggle (`$supportsToggle`) or for the 2.4T alias, `{low}` for DeepSeek V4
     *      Pro; on either API GLM 5.2's `{off: "none", minimal, low, medium: null, max}` and Kimi K3's
     *      `{medium: null}`;
     *    - OpenCode Go's GLM-5.2 (`OPENCODE_GO_GLM52_THINKING_LEVEL_MAP`) and Kimi K2.6 (on/off only),
     *      OpenCode Zen's Grok Build (no explicit effort below high);
     *    - an Ant Ling model that reasons (`$reasoning`) gets `ANT_LING_THINKING_LEVEL_MAP`;
     *    - and last `GITHUB_COPILOT_THINKING_LEVEL_OVERRIDES` for a Copilot id.
     *
     * A string value is what is sent for that level, null means the model does not have the level,
     * and a level the map leaves out is offered under its own name — except `xhigh` and `max`,
     * which are offered only when the map names them (`Model::supportedThinkingLevels()`).
     *
     * Between 2 and 3, `applyModelsDevReasoningOptionMetadata()`: `$effortLevelMap`, the map the
     * generator made of models.dev's `reasoning_options` (`getEffortThinkingLevelMap()`, written as
     * the row's `effortLevelMap`), merged when the caller found `supportsDirectReasoningEffort()` true
     * and null otherwise. The tables carry none until the next regeneration writes them.
     *
     * @param array<string, string|null> $base
     * @param array<string, string|null>|null $effortLevelMap
     * @return array<string, string|null>
     */
    private static function thinkingLevelMap(
        string $provider,
        Api $api,
        string $id,
        array $base = [],
        ?array $effortLevelMap = null,
        bool $reasoning = false,
        bool $supportsToggle = false,
        bool $forceAdaptiveThinking = false,
        bool $noThinkingToggle = false,
    ): array {
        $map = $base;
        $responses = $api === Api::OpenAiResponses;
        $azure = $api === Api::AzureOpenAiResponses;
        $codex = $api === Api::OpenAiCodexResponses;

        // 1. `// models.dev may list Opus 5.5, Sonnet 5.5, and Haiku 5.5 before their effort metadata is complete.`
        if (($provider === Models::ANTHROPIC && in_array($id, ['claude-opus-5-5', 'claude-sonnet-5-5', 'claude-haiku-5-5'], true))
            || ($provider === Models::COPILOT && $id === 'claude-opus-5.5')) {
            // Whether "off" is offered is the Claude arm's `$noThinkingToggle` (upstream #12429).
            $map = [
                ...$map,
                'minimal' => null,
                'low' => 'low',
                'medium' => 'medium',
                'high' => 'high',
                'xhigh' => 'xhigh',
                'max' => 'max',
            ];
        }

        // `applyModelsDevReasoningOptionMetadata()`: `if (thinkingLevelMap) mergeThinkingLevelMap(…)`.
        if ($effortLevelMap !== null) {
            $map = [...$map, ...$effortLevelMap];
        }

        // 3.
        if (($responses || $azure) && str_starts_with($id, 'gpt-5')) {
            $map = [...$map, 'off' => null];
        }

        if (($responses || $azure || $codex) && in_array($id, self::GPT_6_MODEL_IDS, true)) {
            $map = [
                ...$map,
                // `// All reject "minimal" (verified on Codex, October 2026).`
                'off' => in_array($id, self::GPT_6_NO_NONE_EFFORT_MODEL_IDS, true) ? null : 'none',
                'minimal' => null,
                'low' => 'low',
                'medium' => 'medium',
                'high' => 'high',
                'xhigh' => 'xhigh',
                'max' => 'max',
            ];
        }

        if ($provider === Models::COPILOT && str_starts_with($id, 'gpt-5')) {
            $map = [...$map, 'minimal' => 'low'];
        }

        if ($responses && $provider === 'openai' && in_array($id, self::OPENAI_RESPONSES_NONE_REASONING_MODELS, true)) {
            $map = [...$map, 'off' => 'none'];
        }

        // `// xAI models without verified effort options must not send the undocumented "none"/"minimal" efforts.`
        if ($provider === 'xai' && $responses && $map === []) {
            $map = ['off' => null, 'minimal' => null];
        }

        // `supportsOpenAiXhigh(model.id)`.
        if (self::containsAny($id, ['gpt-5.2', 'gpt-5.3', 'gpt-5.4', 'gpt-5.5', 'gpt-5.6', 'gpt-6'])) {
            $map = [...$map, 'xhigh' => 'xhigh'];
        }

        // `supportsOpenAiMax(model)`: the four OpenAI APIs.
        if (self::containsAny($id, ['gpt-5.6', 'gpt-6']) && ($responses || $azure || $codex || $api === Api::OpenAiCompletions)) {
            $map = [...$map, 'max' => 'max'];
        }

        if ($provider === 'openai' && $id === 'gpt-5.5') {
            $map = [...$map, 'minimal' => null];
        }

        if (str_ends_with($id, 'gpt-5.5-pro')) {
            $map = [...$map, 'off' => null, 'minimal' => null, 'low' => null];
        }

        // `// - "max" is available on all adaptive-thinking Claude models.`
        // `// - "xhigh" is only available on Opus 4.7/4.8/5, Sonnet 5, Haiku 5.5, and Fable 5.`
        if (self::containsAny($id, ['opus-4-6', 'opus-4.6', 'sonnet-4-6', 'sonnet-4.6'])) {
            $map = [...$map, 'max' => 'max'];
        }

        if (self::containsAny($id, ['opus-4-7', 'opus-4.7', 'opus-4-8', 'opus-4.8', 'opus-5', 'opus.5', 'sonnet-5', 'sonnet.5', 'haiku-5', 'haiku.5'])) {
            $map = [...$map, 'xhigh' => 'xhigh', 'max' => 'max'];
        }

        if (str_contains($id, 'fable-5')) {
            $map = [...$map, 'xhigh' => 'xhigh', 'max' => 'max'];
        }

        if ($noThinkingToggle) {
            $map = [...$map, 'off' => null];
        }

        if ($api === Api::OpenAiCompletions && str_contains($id, 'deepseek-v4') && $map === []) {
            $map = match (true) {
                $provider === 'openrouter' => [...self::DEEPSEEK_V4_THINKING_LEVEL_MAP, 'xhigh' => 'xhigh', 'max' => null],
                $provider === Models::AZURE => self::AZURE_DEEPSEEK_V4_THINKING_LEVEL_MAP,
                in_array($provider, ['deepseek', 'opencode', 'opencode-go'], true) && str_contains($id, 'deepseek-v4-flash') => self::DEEPSEEK_V4_FLASH_THINKING_LEVEL_MAP,
                default => self::DEEPSEEK_V4_THINKING_LEVEL_MAP,
            };
        }

        if ($provider === Models::OPENAI_CODEX && self::containsAny($id, ['gpt-5.2', 'gpt-5.3', 'gpt-5.4', 'gpt-5.5', 'gpt-5.6', 'gpt-6'])) {
            $map = [...$map, 'minimal' => 'low'];
        }

        // "Kimi K2.7 Code is always-thinking. Official docs say `thinking: { type: "disabled" }` is
        // rejected, and callers can omit the thinking parameter to use the enabled default."
        if (($provider === 'moonshotai' || $provider === 'moonshotai-cn') && ($id === 'kimi-k2.7-code' || $id === 'kimi-k2.7-code-highspeed')) {
            $map = [...$map, 'off' => null];
        }

        // "Kimi Code reports every model as always-thinking." — `{ ...effortLevels, off: null }`.
        if ($provider === 'kimi-coding') {
            $map = [...$map, 'off' => null];
        }

        // "Mercury 2 in instant mode (reasoning_effort: "none") disables tool calling. Mark "off"
        // unsupported so the openai-completions provider omits the reasoning param instead of
        // defaulting to {reasoning:{effort:"none"}}."
        if ($provider === 'openrouter' && str_starts_with($id, 'inception/mercury-2')) {
            $map = [...$map, 'off' => null];
        }

        if ($provider === 'openrouter' && $id === 'z-ai/glm-5.2') {
            $map = [...$map, 'xhigh' => 'xhigh'];
        }

        if ($provider === 'fireworks') {
            if ($api === Api::AnthropicMessages && $forceAdaptiveThinking) {
                // "Qwen Max currently advertises only a toggle. Prefer upstream effort metadata once
                // available instead of replacing it with this fallback." —
                // `getEffortThinkingLevelMap([{type: "effort", values: ["low", "medium", "xhigh"]}])`.
                if ($id === 'accounts/fireworks/models/qwen3p8-max' && $map === []) {
                    $map = ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => null, 'xhigh' => 'xhigh', 'max' => null];
                }

                // "The 2.4T alias omits the verified toggle in models.dev."
                if ($supportsToggle || $id === 'accounts/fireworks/models/qwen3p8-2p4t-a95b') {
                    $map = [...$map, 'off' => 'none'];
                }

                if ($id === 'accounts/fireworks/models/deepseek-v4-pro-0813') {
                    $map = [...$map, 'low' => 'low'];
                }
            }

            // "GLM 5.2 and its fast router support off/high/max. Fireworks maps low and medium to high,
            // so do not expose those aliases as distinct levels."
            if (str_contains($id, 'glm-5p2')) {
                $map = [...$map, 'off' => 'none', 'minimal' => null, 'low' => null, 'medium' => null, 'max' => 'max'];
            }

            // "Fireworks maps medium to high on both APIs; do not expose it as a distinct level."
            if (str_contains($id, 'kimi-k3')) {
                $map = [...$map, 'medium' => null];
            }
        }

        if ($provider === 'opencode-go' && $id === 'glm-5.2') {
            $map = [...$map, ...self::OPENCODE_GO_GLM52_THINKING_LEVEL_MAP];
        }

        // "OpenCode Go exposes Kimi K2.6 thinking as on/off, not distinct effort tiers."
        if ($provider === 'opencode-go' && $id === 'kimi-k2.6') {
            $map = [...$map, 'minimal' => null, 'low' => null, 'medium' => null];
        }

        // "OpenCode Zen Grok Build reasons by default but rejects explicit reasoningEffort."
        if ($provider === 'opencode' && $id === 'grok-build-0.1') {
            $map = [...$map, 'off' => null, 'minimal' => null, 'low' => null, 'medium' => null];
        }

        if ($provider === 'ant-ling' && $reasoning) {
            $map = [...$map, ...self::ANT_LING_THINKING_LEVEL_MAP];
        }

        if ($provider === Models::COPILOT) {
            $map = [...$map, ...(self::COPILOT_THINKING_LEVEL_OVERRIDES[$id] ?? [])];
        }

        return $map;
    }

    /**
     * A row's price: the four rates, and the tiers a row carries under `tiers`.
     *
     * @param list<array{0: int, 1: float, 2: float, 3: float, 4: float}> $tiers
     */
    private static function pricing(float $in, float $out, float $read, float $write, array $tiers = []): Pricing
    {
        return new Pricing($in, $out, $read, $write, array_map(
            static fn (array $tier): ModelCostTier => new ModelCostTier(...$tier),
            $tiers,
        ));
    }

    /**
     * Upstream's generator `supportsDirectReasoningEffort(model)`, the gate on
     * `applyModelsDevReasoningOptionMetadata()`: an Anthropic Messages model only with
     * `forceAdaptiveThinking`, every Responses model (OpenAI's, Azure's, Codex's), and a completions model whose compat — detected,
     * then its own laid over it, as `OpenAiCompat::resolve()` does — says `thinkingFormat: "openai"`
     * and `supportsReasoningEffort`. Any other API is false.
     */
    private static function supportsDirectReasoningEffort(Api $api, string $provider, string $baseUrl, string $id, OpenAiCompat|AnthropicMessagesCompat|BedrockCompat|null $compat): bool
    {
        if ($api === Api::AnthropicMessages) {
            return $compat instanceof AnthropicMessagesCompat && $compat->forceAdaptiveThinking === true;
        }

        if ($api === Api::OpenAiResponses || $api === Api::AzureOpenAiResponses || $api === Api::OpenAiCodexResponses) {
            return true;
        }

        if ($api !== Api::OpenAiCompletions) {
            return false;
        }

        $detected = OpenAiCompat::detect($baseUrl, $provider, $id);
        $explicit = $compat instanceof OpenAiCompat ? $compat : null;

        return ($explicit?->thinkingFormat ?? $detected->thinkingFormat) === 'openai'
            && ($explicit?->reasoningEffort ?? $detected->reasoningEffort) === true;
    }

    /**
     * Upstream's generator `applyPromptCacheMetadata()`: direct Anthropic on its own API gets
     * `ANTHROPIC_PROMPT_CACHE`, and so does every Copilot Claude model: "Copilot keeps Anthropic's
     * cache lifetimes: a default entry was hit after 270 s and missed after 330 s, a `ttl: "1h"` entry
     * was hit after 420 s (#12316, checked 2026-11-23)." Nothing else gets anything — no OpenAI
     * lifetimes, so pig does not warm OpenAI prompt caches.
     *
     * @return array{short: int, long: int}|null
     */
    private static function promptCache(string $provider, Api $api): ?array
    {
        return ($provider === Models::ANTHROPIC || $provider === Models::COPILOT) && $api === Api::AnthropicMessages ? self::ANTHROPIC_PROMPT_CACHE : null;
    }

    /**
     * Upstream's generator `applyAnthropicAllowedFallbackModelMetadata()`, over the `anthropic` rows:
     * each model in `ANTHROPIC_ALLOWED_FALLBACK_MODELS` that exists gets the fallbacks that exist —
     * only managed-effort ones for a managed-effort model — with their own prices, and nothing when
     * none is left.
     *
     * @param array<string, Model> $models
     * @return array<string, Model>
     */
    private static function withAllowedFallbackModels(array $models): array
    {
        foreach (self::ANTHROPIC_ALLOWED_FALLBACK_MODELS as $id => $fallbackIds) {
            $model = $models[Models::ANTHROPIC . '/' . $id] ?? null;

            if ($model === null || !$model->compat instanceof AnthropicMessagesCompat) {
                continue;
            }

            if ($model->compat->supportsMidConvoEffort === true) {
                $fallbackIds = array_values(array_filter($fallbackIds, AnthropicMessagesCompat::supportsMidConvoEffortModel(...)));
            }

            $allowed = [];

            foreach ($fallbackIds as $fallbackId) {
                $fallback = $models[Models::ANTHROPIC . '/' . $fallbackId] ?? null;

                if ($fallback !== null) {
                    $allowed[] = ['provider' => $fallback->provider, 'model' => $fallback->id, 'cost' => $fallback->pricing];
                }
            }

            if ($allowed === []) {
                continue;
            }

            $models[Models::ANTHROPIC . '/' . $id] = new Model(
                $model->id,
                $model->name,
                $model->api,
                $model->provider,
                $model->baseUrl,
                $model->contextWindow,
                $model->maxTokens,
                $model->reasoning,
                $model->input,
                $model->pricing,
                $model->headers,
                $model->compat->withAllowedFallbackModels($allowed),
                $model->thinkingLevelMap,
                $model->inputLimits,
                $model->promptCache,
            );
        }

        return $models;
    }

    /**
     * Upstream's generator `applyOpenAIGrammarToolCompatMetadata()`, the id half: `/^gpt-(\d+)/` with
     * the number at least 5 — "OpenAI rejects `type: "custom"` tools for pre-GPT-5 models (gpt-4.x,
     * gpt-4o, o-series)". The provider half (`openai`, `github-copilot`, … on a Responses API) is
     * where this is called from.
     */
    private static function isGrammarToolModel(string $id): bool
    {
        return preg_match('/^gpt-(\d+)/', $id, $match) === 1 && (int) $match[1] >= 5;
    }

    /**
     * A Bedrock row's compat: `supportsStrictMode` where models.dev says `structured_output`, and
     * upstream's `NO_REASONING_REPLAY_FAMILIES` (#12555) — "Kimi K3 and K3.1 fail on Converse with
     * InternalServerException when reasoning from earlier turns is sent back; their AWS model cards
     * say to drop it." Null when neither applies.
     */
    private static function bedrockCompat(string $id, bool $strictMode): ?BedrockCompat
    {
        $noReplay = str_contains($id, 'moonshotai.kimi-k3');

        if (!$strictMode && !$noReplay) {
            return null;
        }

        return new BedrockCompat(
            supportsStrictMode: $strictMode ? true : null,
            supportsReasoningReplay: $noReplay ? false : null,
        );
    }

    /**
     * A Copilot Responses model's compat: the grammar-tools flag where it applies, and upstream's
     * `applyOpenAIResponsesTranscriptMetadata()` — "OpenCode Zen, OpenCode Go, and GitHub Copilot pass
     * both those messages and `additional_tools` items through to OpenAI unchanged; tool search is not
     * verified through those proxies" — so mid-conversation system messages for the ids in
     * `OPENAI_MID_CONVO_SYSTEM_MESSAGE_MODEL_IDS`, additional tools for those in
     * `OPENAI_TOOL_SEARCH_MODEL_IDS`, and no tool search. And `supportsStrictMode` on every one:
     * "Copilot's /responses treats a function tool without `strict` as strict and fills omitted optional
     * arguments with "" or invented values (#12286); it accepts both `strict: false` and `strict: true`."
     * Then upstream #12316: mid-conversation system messages for `COPILOT_MID_CONVO_SYSTEM_MESSAGE_MODEL_IDS`
     * too, and `supportsMidConvoEffort` for `OPENAI_MID_CONVO_EFFORT_MODEL_IDS` — "Copilot applies
     * `configuration_update` effort items and keeps the prompt cache across effort changes, which a
     * changed `reasoning.effort` drops (#12316, checked 2026-11-23)."
     */
    private static function copilotResponsesCompat(string $id): OpenAiCompat
    {
        $grammar = self::isGrammarToolModel($id);
        $transcript = in_array($id, self::OPENAI_MID_CONVO_SYSTEM_MESSAGE_MODEL_IDS, true)
            || in_array($id, self::COPILOT_MID_CONVO_SYSTEM_MESSAGE_MODEL_IDS, true);

        return new OpenAiCompat(
            strictMode: true,
            grammarTools: $grammar ? true : null,
            supportsMidConvoSystemMessages: $transcript ? true : null,
            supportsAdditionalTools: in_array($id, self::OPENAI_TOOL_SEARCH_MODEL_IDS, true) ? true : null,
            supportsMidConvoEffort: in_array($id, self::OPENAI_MID_CONVO_EFFORT_MODEL_IDS, true) ? true : null,
        );
    }

    /**
     * Upstream's `processZaiModels()` compat for a z.ai model, on both of its plans (`zai` and
     * `zai-coding-cn`): no `developer` role, the `zai` thinking format, `supportsReasoningEffort` when the
     * row has verified efforts (its `thinkingLevelMap`), and `zaiToolStream` for every model but the
     * four that do not take it. `completionsCompat()` lays it over what the generator detects.
     */
    private static function zaiCompat(string $id, bool $hasThinkingLevelMap): OpenAiCompat
    {
        return new OpenAiCompat(
            developerRole: false,
            reasoningEffort: $hasThinkingLevelMap ? true : null,
            thinkingFormat: 'zai',
            zaiToolStream: in_array($id, self::ZAI_TOOL_STREAM_UNSUPPORTED_MODELS, true) ? null : true,
        );
    }

    /** @param list<string> $needles */
    private static function containsAny(string $haystack, array $needles): bool
    {
        foreach ($needles as $needle) {
            if (str_contains($haystack, $needle)) {
                return true;
            }
        }

        return false;
    }

    /**
     * An Azure row's compat, as upstream's generator leaves the clone: `applyOpenAIGrammarToolCompatMetadata()`
     * (`azure` is one of `OPENAI_GRAMMAR_TOOL_PROVIDERS`) for `gpt-<n>` with n >= 5 on the Responses API,
     * and nothing else there; and for DeepSeek V4 Pro on Chat Completions the DeepSeek row's compat
     * (`requiresReasoningContentOnAssistantMessages`, and `supportsStrictMode` from detection) under
     * Azure's own: "Azure 400s on DeepSeek's `thinking` field and on every prompt cache parameter,
     * discards a `developer` system message unbilled once reasoning_effort is set, and honours mid-convo
     * ones (#9645)."
     */
    private static function azureCompat(Api $api, string $id): ?OpenAiCompat
    {
        if ($api === Api::OpenAiCompletions) {
            return new OpenAiCompat(
                developerRole: false,
                reasoningContentOnAssistantMessages: true,
                strictMode: true,
                thinkingFormat: 'openai',
                supportsLongCacheRetention: false,
                supportsMidConvoSystemMessages: true,
            );
        }

        return self::isGrammarToolModel($id) ? new OpenAiCompat(grammarTools: true) : null;
    }

    /**
     * A Codex row's compat: `applyOpenAIGrammarToolCompatMetadata()` for `gpt-<n>` with n >= 5,
     * `applyOpenAIToolSearchMetadata()` — tool search for `OPENAI_TOOL_SEARCH_MODEL_IDS`, and
     * `additional_tools` for `OPENAI_CODEX_ADDITIONAL_TOOLS_MODEL_IDS` — and
     * `applyOpenAIResponsesTranscriptMetadata()`'s mid-conversation system messages for the same ids,
     * and `supportsMidConvoEffort` for `OPENAI_MID_CONVO_EFFORT_MODEL_IDS` (#12269).
     */
    private static function codexCompat(string $id): ?OpenAiCompat
    {
        $grammar = self::isGrammarToolModel($id);
        $toolSearch = in_array($id, self::OPENAI_TOOL_SEARCH_MODEL_IDS, true);

        if (!$grammar && !$toolSearch) {
            return null;
        }

        return new OpenAiCompat(
            grammarTools: $grammar ? true : null,
            supportsMidConvoSystemMessages: $toolSearch ? true : null,
            supportsToolSearch: $toolSearch ? true : null,
            supportsAdditionalTools: $toolSearch && in_array($id, self::OPENAI_CODEX_ADDITIONAL_TOOLS_MODEL_IDS, true) ? true : null,
            supportsMidConvoEffort: in_array($id, self::OPENAI_MID_CONVO_EFFORT_MODEL_IDS, true) ? true : null,
        );
    }

    /**
     * What Copilot rejects, attached to the model rather than guessed from the host.
     *
     * `store` and the `developer` role are refused. `reasoning_effort` is sent where models.dev lists
     * effort levels for the model — upstream's `supportsReasoningEffort: source.reasoningOptions?.some(
     * (option) => option.type === "effort") ?? false` (#12110), which is the row having an
     * `effortLevelMap` (`$efforts`). A method and not a constant because `new` is not allowed in a
     * class constant, and explicit rather than `OpenAiCompat::detect()` because Copilot's base URL is
     * whatever the token says it is — an enterprise install answers at `copilot-api.<domain>`, which
     * contains no `githubcopilot.com` for a host check to find.
     */
    private static function copilotCompat(string $id, bool $efforts): OpenAiCompat
    {
        // `strictMode` is upstream's generated metadata rather than its Copilot block: detection
        // at generation time gives every Copilot completions model `supportsStrictMode: true`.
        // `applyOpenAICompletionsTranscriptMetadata()`: "GitHub Copilot forwards K3 text but
        // silently drops its tool-bearing message" — system text mid-conversation, no tool additions.
        return new OpenAiCompat(
            store: false,
            developerRole: false,
            reasoningEffort: $efforts,
            strictMode: true,
            supportsMidConvoSystemMessages: $id === 'kimi-k3' ? true : null,
        );
    }

    /** @return list<Model> every built-in chat model, in the order `Models::all()` lists them */
    public static function chat(): array
    {
        $models = [];

        foreach (self::ANTHROPIC_MODELS as $id => $row) {
            [$name, $window, $maxTokens, $reasoning, $in, $out, $read, $write] = $row;
            // Upstream's generator: `supportsStrictTools: true` on every `anthropic` provider
            // model (`applyStrictToolCompatMetadata()`), `forceAdaptiveThinking` and
            // `supportsTemperature: false` by id, `supportsMidConvoEffort` by id — absent, not
            // false, where it writes nothing. See `AnthropicMessagesCompat::forBuiltIn()`.
            $compat = AnthropicMessagesCompat::forBuiltIn(Models::ANTHROPIC, $id);
            $models[Models::ANTHROPIC . '/' . $id] = new Model(
                $id,
                $name,
                Api::AnthropicMessages,
                Models::ANTHROPIC,
                self::ANTHROPIC_BASE_URL,
                $window,
                $maxTokens,
                $reasoning,
                ['text', 'image'],
                self::pricing($in, $out, $read, $write, $row['tiers'] ?? []),
                compat: $compat,
                thinkingLevelMap: self::thinkingLevelMap(
                    Models::ANTHROPIC,
                    Api::AnthropicMessages,
                    $id,
                    // The gate reads the compat as `applyModelsDevReasoningOptionMetadata()` finds it:
                    // the `anthropic` arm of `loadModelsDevData()` writes none, and
                    // `forceAdaptiveThinking` arrives only in `applyThinkingLevelMetadata()`, which
                    // runs after it. So models.dev's efforts never reach these rows.
                    effortLevelMap: self::supportsDirectReasoningEffort(Api::AnthropicMessages, Models::ANTHROPIC, self::ANTHROPIC_BASE_URL, $id, null) ? ($row['effortLevelMap'] ?? null) : null,
                    noThinkingToggle: ($row['noThinkingToggle'] ?? false) === true,
                ),
                inputLimits: Models::inputLimits(Models::ANTHROPIC, ['text', 'image'], $window),
                promptCache: self::promptCache(Models::ANTHROPIC, Api::AnthropicMessages),
            );
        }

        $models = self::withAllowedFallbackModels($models);

        foreach (self::OPENAI_MODELS as $id => $row) {
            [$name, $window, $maxTokens, $reasoning, $images, $in, $out, $read, $write] = $row;
            $input = $images ? ['text', 'image'] : ['text'];
            $models['openai/' . $id] = new Model(
                $id,
                $name,
                Api::OpenAiResponses,
                'openai',
                'https://api.openai.com/v1',
                $window,
                $maxTokens,
                $reasoning,
                $input,
                self::pricing($in, $out, $read, $write, $row['tiers'] ?? []),
                // Upstream's generator (`applyStrictToolCompatMetadata()`) gives every `openai`
                // provider model on the Responses API `supportsStrictMode: true`,
                // `applyOpenAIGrammarToolCompatMetadata()` gives `gpt-<n>` with n >= 5
                // `supportsOpenAIGrammarTools: true`, and `applyOpenAIExplicitPromptCacheMetadata()`
                // gives the ones that charge for cache writes (GPT-5.6 on) `supportsExplicitPromptCacheMode`.
                compat: new OpenAiCompat(
                    strictMode: true,
                    grammarTools: self::isGrammarToolModel($id) ? true : null,
                    supportsExplicitPromptCacheMode: $write > 0 ? true : null,
                    // `applyOpenAIToolSearchMetadata()` and `applyOpenAIResponsesTranscriptMetadata()`.
                    supportsMidConvoSystemMessages: in_array($id, self::OPENAI_MID_CONVO_SYSTEM_MESSAGE_MODEL_IDS, true) ? true : null,
                    supportsToolSearch: in_array($id, self::OPENAI_TOOL_SEARCH_MODEL_IDS, true) ? true : null,
                    supportsAdditionalTools: in_array($id, self::OPENAI_TOOL_SEARCH_MODEL_IDS, true) ? true : null,
                    // `applyOpenAIMidConvoEffortMetadata()` (#10853).
                    supportsMidConvoEffort: in_array($id, self::OPENAI_MID_CONVO_EFFORT_MODEL_IDS, true) ? true : null,
                ),
                // `supportsDirectReasoningEffort()` is true for every Responses model.
                thinkingLevelMap: self::thinkingLevelMap('openai', Api::OpenAiResponses, $id, effortLevelMap: $row['effortLevelMap'] ?? null),
                inputLimits: Models::inputLimits('openai', $input, $window),
            );
        }

        foreach (self::GOOGLE_MODELS as $id => $row) {
            [$name, $window, $maxTokens, $reasoning, $images, $in, $out, $read, $write] = $row;
            $input = $images ? ['text', 'image'] : ['text'];

            $models['google/' . $id] = new Model(
                $id,
                $name,
                Api::GoogleGenerativeAi,
                'google',
                'https://generativelanguage.googleapis.com/v1beta',
                $window,
                $maxTokens,
                $reasoning,
                $input,
                self::pricing($in, $out, $read, $write, $row['tiers'] ?? []),
                // `getGoogleThinkingLevelMap()` with the measured corrections over it, as the
                // generator writes it; see the table's docblock.
                thinkingLevelMap: self::thinkingLevelMap('google', Api::GoogleGenerativeAi, $id, $row['thinkingLevelMap'] ?? []),
                inputLimits: Models::inputLimits('google', $input, $window),
            );
        }

        foreach (self::GOOGLE_VERTEX_MODELS as $id => $row) {
            [$name, $window, $maxTokens, $reasoning, $images, $in, $out, $read, $write] = $row;
            $input = $images ? ['text', 'image'] : ['text'];

            $models[Models::GOOGLE_VERTEX . '/' . $id] = new Model(
                $id,
                $name,
                Api::GoogleVertex,
                Models::GOOGLE_VERTEX,
                self::VERTEX_BASE_URL,
                $window,
                $maxTokens,
                $reasoning,
                $input,
                self::pricing($in, $out, $read, $write),
                thinkingLevelMap: self::thinkingLevelMap(Models::GOOGLE_VERTEX, Api::GoogleVertex, $id, $row['thinkingLevelMap'] ?? []),
                inputLimits: Models::inputLimits(Models::GOOGLE_VERTEX, $input, $window),
            );
        }

        // In the order the tables have always been listed in, which is the order `--list-models`
        // and `/model` show them: Mistral sits between Groq and xAI though it is no longer one of the
        // OpenAI-compatible ones.
        $compatible = [
            'cerebras' => self::CEREBRAS_MODELS,
            'groq' => self::GROQ_MODELS,
            'mistral' => self::MISTRAL_MODELS,
            'xai' => self::XAI_MODELS,
            'zai' => self::ZAI_MODELS,
        ];

        foreach ($compatible as $provider => $table) {
            if ($provider === 'mistral') {
                self::addMistralModels($models);

                continue;
            }

            if ($provider === 'xai') {
                self::addXaiModels($models);

                continue;
            }

            foreach ($table as $id => $row) {
                [$name, $window, $maxTokens, $reasoning, $images, $in, $out, $read, $write] = $row;
                $input = $images ? ['text', 'image'] : ['text'];
                // Upstream's `processZaiModels()` compat for z.ai, nothing of their own for the other
                // two, and `applyOpenAICompletionsCompatMetadata()` under it for every one.
                $compat = self::completionsCompat(
                    $provider,
                    self::OPENAI_COMPATIBLE[$provider],
                    $id,
                    $provider === 'zai' ? self::zaiCompat($id, isset($row['thinkingLevelMap'])) : null,
                );
                $models[$provider . '/' . $id] = new Model(
                    $id,
                    $name,
                    Api::OpenAiCompletions,
                    $provider,
                    self::OPENAI_COMPATIBLE[$provider],
                    $window,
                    $maxTokens,
                    $reasoning,
                    $input,
                    self::pricing($in, $out, $read, $write, $row['tiers'] ?? []),
                    compat: $compat,
                    thinkingLevelMap: self::thinkingLevelMap(
                        $provider,
                        Api::OpenAiCompletions,
                        $id,
                        $row['thinkingLevelMap'] ?? [],
                        effortLevelMap: self::supportsDirectReasoningEffort(Api::OpenAiCompletions, $provider, self::OPENAI_COMPATIBLE[$provider], $id, $compat) ? ($row['effortLevelMap'] ?? null) : null,
                    ),
                    inputLimits: Models::inputLimits($provider, $input, $window),
                );
            }
        }

        foreach (self::AMAZON_BEDROCK_MODELS as $id => $row) {
            [$name, $window, $maxTokens, $reasoning, $images, $in, $out, $read, $write] = $row;
            $input = $images ? ['text', 'image'] : ['text'];

            $models[Models::AMAZON_BEDROCK . '/' . $id] = new Model(
                $id,
                $name,
                Api::BedrockConverseStream,
                Models::AMAZON_BEDROCK,
                // Upstream's generator `getBedrockBaseUrl()`.
                str_starts_with($id, 'eu.') ? 'https://bedrock-runtime.eu-central-1.amazonaws.com' : 'https://bedrock-runtime.us-east-1.amazonaws.com',
                $window,
                $maxTokens,
                $reasoning,
                $input,
                self::pricing($in, $out, $read, $write, $row['tiers'] ?? []),
                compat: self::bedrockCompat($id, ($row['strictMode'] ?? false) === true),
                thinkingLevelMap: self::thinkingLevelMap(
                    Models::AMAZON_BEDROCK,
                    Api::BedrockConverseStream,
                    $id,
                    $row['thinkingLevelMap'] ?? [],
                    noThinkingToggle: ($row['noThinkingToggle'] ?? false) === true,
                ),
                inputLimits: Models::inputLimits(Models::AMAZON_BEDROCK, $input, $window),
            );
        }

        foreach (self::AZURE_MODELS as $id => $row) {
            [$name, $api, $window, $maxTokens, $reasoning, $images, $in, $out, $read, $write] = $row;
            $input = $images ? ['text', 'image'] : ['text'];
            $models[Models::AZURE . '/' . $id] = new Model(
                $id,
                $name,
                $api,
                Models::AZURE,
                '',
                $window,
                $maxTokens,
                $reasoning,
                $input,
                self::pricing($in, $out, $read, $write, $row['tiers'] ?? []),
                compat: self::azureCompat($api, $id),
                thinkingLevelMap: self::thinkingLevelMap(Models::AZURE, $api, $id),
                inputLimits: Models::inputLimits(Models::AZURE, $input, $window),
            );
        }

        foreach (self::OPENAI_CODEX_MODELS as $id => $row) {
            [$name, $window, $maxTokens, $reasoning, $images, $in, $out, $read, $write] = $row;
            $input = $images ? ['text', 'image'] : ['text'];
            $models[Models::OPENAI_CODEX . '/' . $id] = new Model(
                $id,
                $name,
                Api::OpenAiCodexResponses,
                Models::OPENAI_CODEX,
                self::OPENAI_CODEX_BASE_URL,
                $window,
                $maxTokens,
                $reasoning,
                $input,
                self::pricing($in, $out, $read, $write, $row['tiers'] ?? []),
                compat: self::codexCompat($id),
                thinkingLevelMap: self::thinkingLevelMap(Models::OPENAI_CODEX, Api::OpenAiCodexResponses, $id),
                inputLimits: Models::inputLimits(Models::OPENAI_CODEX, $input, $window),
            );
        }

        self::addCatalogueModels($models);

        // Last, so the table reads direct providers first — which is not what decides a bare
        // id (`RESOLD` is), but does decide the order `--list-models` and `/model` list them in.
        foreach (self::COPILOT_MODELS as $id => $row) {
            [$name, $api, $window, $maxTokens, $reasoning, $images, $in, $out, $read, $write] = $row;
            $input = $images ? ['text', 'image'] : ['text'];
            $compat = match ($api) {
                Api::OpenAiCompletions => self::copilotCompat($id, isset($row['effortLevelMap'])),
                // Upstream's generator for a Copilot Claude, with its #12316 and #12332 rules — see
                // `AnthropicMessagesCompat::forBuiltIn()`.
                Api::AnthropicMessages => AnthropicMessagesCompat::forBuiltIn(Models::COPILOT, $id),
                // `applyOpenAIGrammarToolCompatMetadata()`: Copilot passes OpenAI's custom
                // grammar tools through on the Responses API, for `gpt-<n>` with n >= 5; and
                // `applyOpenAIResponsesTranscriptMetadata()`.
                Api::OpenAiResponses => self::copilotResponsesCompat($id),
                default => null,
            };
            $models[Models::COPILOT . '/' . $id] = new Model(
                $id,
                $name,
                $api,
                Models::COPILOT,
                self::COPILOT_BASE_URL,
                $window,
                $maxTokens,
                $reasoning,
                $input,
                self::pricing($in, $out, $read, $write, $row['tiers'] ?? []),
                self::COPILOT_HEADERS,
                $compat,
                thinkingLevelMap: self::thinkingLevelMap(
                    Models::COPILOT,
                    $api,
                    $id,
                    $row['thinkingLevelMap'] ?? [],
                    // The compat as the gate finds it: a Claude row's is `getAnthropicMessagesCompat()`
                    // alone (no `forceAdaptiveThinking` yet, see the Anthropic rows), the others' is
                    // what `loadModelsDevData()` wrote, which is what they end with.
                    effortLevelMap: self::supportsDirectReasoningEffort($api, Models::COPILOT, self::COPILOT_BASE_URL, $id, $api === Api::AnthropicMessages ? null : $compat) ? ($row['effortLevelMap'] ?? null) : null,
                    noThinkingToggle: ($row['noThinkingToggle'] ?? false) === true,
                ),
                inputLimits: Models::inputLimits(Models::COPILOT, $input, $window),
                promptCache: self::promptCache(Models::COPILOT, $api),
            );
        }

        return array_values($models);
    }

    /** @return list<ClassifierModel> */
    public static function classifiers(): array
    {
        $models = [];

        foreach (self::CLASSIFIER_MODELS as $key => $row) {
            [$name, $api, $baseUrl, $window, $input, $in, $out, $read, $write] = $row;
            [$provider, $id] = explode('/', $key, 2);
            // Copilot's classifier carries Copilot's static headers, as its chat models do (upstream #11679).
            $headers = $provider === 'github-copilot' ? self::COPILOT_HEADERS : [];
            $models[$key] = new ClassifierModel($id, $name, $api, $provider, $baseUrl, $window, $input, self::pricing($in, $out, $read, $write, $row['tiers'] ?? []), $headers, compat: SystemOneCompat::fromArray($row['compat'] ?? null));
        }

        return array_values($models);
    }

    /** @return list<ImageModel> */
    public static function images(): array
    {
        $models = [];

        foreach (self::IMAGE_MODELS as $key => $row) {
            [$name, $api, $baseUrl, $input, $output, $in, $out, $read, $write] = $row;
            [$provider, $id] = explode('/', $key, 2);
            // Absent is "image tokens cost `output`", not free.
            $pricing = new Pricing($in, $out, $read, $write, imageOutput: $row['imageOutput'] ?? null);
            // `applyImageInputMetadata(model)`, which an image model gets with no context window.
            $models[$key] = new ImageModel($id, $name, $api, $provider, $baseUrl, $input, $output, $pricing, inputLimits: Models::inputLimits($provider, $input, 0));
        }

        return array_values($models);
    }

    /**
     * The catalogue as its files: `manifest.json` (`generatedAt`, and the providers in the order of
     * the chat models and then any provider with no chat model) and one `<provider>.json` each, its
     * chat, classifier and image models in that order.
     *
     * @return array<string, string> file name => contents
     */
    public static function files(): array
    {
        $byProvider = [];

        foreach ([...self::chat(), ...self::classifiers(), ...self::images()] as $model) {
            $byProvider[$model->provider][] = $model;
        }

        $files = ['manifest.json' => json_encode(['generatedAt' => self::GENERATED_AT, 'providers' => array_keys($byProvider)], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . "\n"];

        foreach ($byProvider as $provider => $models) {
            $files["{$provider}.json"] = ModelJson::file($models);
        }

        return $files;
    }
}
