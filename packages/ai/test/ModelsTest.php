<?php

declare(strict_types=1);

namespace Pig\Ai\Test;

use PHPUnit\Framework\TestCase;
use Pig\Ai\AnthropicMessagesCompat;
use Pig\Ai\Api;
use Pig\Ai\BedrockCompat;
use Pig\Ai\Cost;
use Pig\Ai\Model;
use Pig\Ai\Models;
use Pig\Ai\OpenAiCompat;
use Pig\Ai\Pricing;
use Pig\Ai\ModelCostTier;
use Pig\Ai\Usage;
use Pig\Scripts\BuiltinCatalog;

// The rules that make the catalogue's rows, which pig itself never loads.
require_once __DIR__ . '/../../../scripts/BuiltinCatalog.php';

/**
 * The table of models, and what it costs to run one.
 *
 * **This file used to assert what the catalogue contained**: 178 models, a count per provider, and
 * eleven named rows checked to the token and the cent. Those assertions were right for a table
 * transcribed by hand — the docblock on the count said so, *"the way it goes wrong is a row quietly
 * missing or doubled"* — and the first regeneration from models.dev turned sixteen of them red
 * without a single thing being wrong with pig. A test that names `claude-opus-4-1` is a test that
 * expires when Anthropic retires it.
 *
 * So what is asserted here now is what pig does, not what providers sell: every row is built whole,
 * every provider pig claims is present, the resale rule holds, the figures are per model rather than
 * one set for all, and the money arithmetic is the money arithmetic. Where a case needs *a* model
 * with some property, it **finds one in the table** rather than naming one — and says so loudly if
 * the table cannot supply it, because that absence is itself a finding.
 */
final class ModelsTest extends TestCase
{
    public function testEveryModelInTheTableIsBuiltWhole(): void
    {
        $models = Models::all();

        // No count, on purpose — see the class docblock. But an empty table has to fail, or every
        // `foreach` below would pass by having nothing to walk.
        $this->assertNotEmpty($models);

        foreach ($models as $model) {
            $this->assertNotSame('', $model->id, 'a model with no id cannot be selected');
            $this->assertNotSame('', $model->name);
            $this->assertGreaterThan(0, $model->contextWindow, $model->id);
            $this->assertGreaterThan(0, $model->maxTokens, $model->id);

            // OpenRouter lists its routers (`openrouter/auto`, …) at -1 per token, a price that depends
            // on the model the request is routed to, and upstream's generator passes it through
            // (`parseFloat(prompt) * 1_000_000`) — so -1,000,000 is the one negative price, and only
            // there.
            foreach ([$model->pricing->input, $model->pricing->output] as $price) {
                if ($price < 0.0) {
                    $this->assertSame(['openrouter', -1_000_000.0], [$model->provider, $price], $model->id);
                }
            }
        }
    }

    /**
     * Every provider pig says it can talk to has something to talk to.
     *
     * This is the half of the old count test that is pig's business rather than models.dev's: a
     * *whole provider* going missing is a bug — a regeneration that quietly emptied one, a
     * renamed key in the catalogue, a table whose markers were lost — and it reads downstream as
     * "no such model" for everything that provider sells.
     */
    public function testEveryProviderPigClaimsCanBeTalkedToHasModels(): void
    {
        $counts = [];

        foreach (Models::all() as $model) {
            $counts[$model->provider] = ($counts[$model->provider] ?? 0) + 1;
        }

        foreach (Models::providers() as $provider) {
            $this->assertArrayHasKey($provider, $counts, "{$provider} is listed and has no models");
            $this->assertGreaterThan(0, $counts[$provider]);
        }

        // And nothing in the table names a provider that is not on the list, which would be a
        // model nothing knows how to authenticate.
        foreach (array_keys($counts) as $provider) {
            $this->assertContains($provider, Models::providers(), "{$provider} is in the table and not listed");
        }
    }

    public function testEveryModelSpeaksAProtocolThatIsPorted(): void
    {
        foreach (Models::all() as $model) {
            // A model that can be selected and then not talked to is a worse answer than
            // "no such model" — which is the whole reason the table is not every model there is.
            $this->assertContains(
                $model->api,
                [
                    Api::AnthropicMessages,
                    Api::OpenAiCompletions,
                    Api::OpenAiResponses,
                    Api::GoogleGenerativeAi,
                    Api::MistralConversations,
                    Api::GoogleVertex,
                    Api::BedrockConverseStream,
                    Api::AzureOpenAiResponses,
                    Api::OpenAiCodexResponses,
                    Api::GoogleInteractions,
                ],
                $model->id . ' speaks ' . $model->api->value,
            );
        }
    }

    public function testAnthropicsOwnModelsAreAllPricedAndAllSpeakItsApi(): void
    {
        $anthropic = self::of(Models::ANTHROPIC);

        foreach ($anthropic as $model) {
            $this->assertSame(Api::AnthropicMessages, $model->api);

            // None of these is free, so a zero here would quietly report a free session.
            $this->assertGreaterThan(0.0, $model->pricing->input, $model->id);
            $this->assertGreaterThan(0.0, $model->pricing->output, $model->id);
        }
    }

    public function testAnIdTwoProvidersClaimMeansTheDirectOne(): void
    {
        // Unique ids were what made `get()` honest, and Copilot's table is where that stopped
        // being true: it serves OpenAI's and Google's models under their own names. So the rule
        // is written down instead — `Models::RESOLD` — and this is what it buys. The id is found
        // rather than named, because which ids Copilot resells is the catalogue's business.
        [$id, $direct, $reseller] = self::sharedId();

        $this->assertSame($direct, Models::get($id)?->provider, $id);
        $this->assertSame($reseller, Models::find($reseller, $id)?->provider, $id);

        // Vertex AI serves Google's ids too, and is on the list for it.
        $this->assertSame('google', Models::get('gemini-3.5-flash-lite')?->provider);
        $this->assertSame('google-vertex', Models::find('google-vertex', 'gemini-3.5-flash-lite')?->provider);
    }

    public function testEveryDuplicatedIdIsOneOfTheResoldOnes(): void
    {
        $seen = [];

        foreach (Models::all() as $model) {
            $other = $seen[$model->id] ?? null;

            // The claim this replaces the uniqueness check with: two providers may share an
            // id only when one of them is reselling. Any other collision is a typo in a table
            // and would make `get()` answer with whichever was written first.
            if ($other !== null) {
                $this->assertTrue(
                    Models::isResold($model->provider) || Models::isResold($other),
                    "{$model->id} is claimed by {$other} and {$model->provider}, neither reselling",
                );
            }

            $seen[$model->id] = $model->provider;
        }
    }

    public function testAnIdOnlyAResellerHasIsStillFound(): void
    {
        // A resold id is never the first answer, but it is still an answer. Which id that is
        // changes with the catalogue — it was `oswe-vscode-prime` when this was written and that
        // model is gone — so one is found.
        $models = Models::all();
        $direct = [];

        foreach ($models as $model) {
            if (!Models::isResold($model->provider)) {
                $direct[$model->id] = true;
            }
        }

        foreach ($models as $model) {
            if (Models::isResold($model->provider) && !isset($direct[$model->id])) {
                $this->assertSame($model->provider, Models::get($model->id)?->provider, $model->id);

                return;
            }
        }

        // Not a skip: every resold id also being a direct one would mean the fallback in `get()`
        // is unreachable, which is worth knowing rather than passing over.
        $this->fail('no reseller has an id of its own, so the fallback in get() is dead code');
    }

    public function testTheFiguresAreTheModelsOwnAndNotOneSetForAll(): void
    {
        // The thing this table exists to fix: an invented 64k ceiling on a model that caps lower
        // is a request the provider rejects, from a flag that looked fine. Asserted as spread
        // rather than as two named models, since which models exist is not pig's to decide.
        $windows = [];
        $outputs = [];
        $reasoning = [];

        foreach (Models::all() as $model) {
            $windows[$model->contextWindow] = true;
            $outputs[$model->maxTokens] = true;
            $reasoning[$model->reasoning ? 'yes' : 'no'] = true;
        }

        $this->assertGreaterThan(1, count($windows), 'every model has the same context window');
        $this->assertGreaterThan(1, count($outputs), 'every model has the same output cap');
        $this->assertCount(2, $reasoning, 'reasoning is the same for every model in the table');
    }

    public function testAnUnknownIdIsNullRatherThanAGuess(): void
    {
        $model = self::anyFrom(Models::ANTHROPIC);

        $this->assertNull(Models::get('no-such-model'));
        $this->assertNull(Models::find('openai', $model->id));
        $this->assertNotNull(Models::find(Models::ANTHROPIC, $model->id));
    }

    /**
     * Which built-in models take strict tools, as upstream's generated catalogue says: OpenAI's own
     * Responses models, and every `openai-completions` provider but Cerebras, Moonshot, Together and
     * NVIDIA (and Cloudflare's gateway, which pig does not ship) — the generator's
     * `detectOpenAICompletionsCompat()`, with Moonshot's, Together's and NVIDIA's own compat saying
     * false outright. Copilot's completions models too. Everything else is false by default. Without
     * this the `constrainedSampling` the built-in tools declare reached nothing.
     */
    public function testTheBuiltInModelsThatTakeStrictToolsSaySo(): void
    {
        foreach (Models::all() as $model) {
            $expected = match (true) {
                // `applyStrictToolCompatMetadata()`: `openai` and Cloudflare's gateway on the Responses API,
                // and Copilot's, which treats a tool without `strict` as strict (upstream #12286).
                $model->api === Api::OpenAiResponses => in_array($model->provider, ['openai', 'cloudflare-ai-gateway', Models::COPILOT], true),
                $model->api === Api::OpenAiCompletions => !in_array($model->provider, ['cerebras', 'moonshotai', 'moonshotai-cn', 'kimi-coding', 'together', 'nvidia', 'cloudflare-ai-gateway'], true),
                $model->api === Api::AnthropicMessages => in_array($model->provider, [Models::ANTHROPIC, Models::COPILOT], true), // Copilot: upstream #12332
                default => false,
            };
            $actual = match (true) {
                $model->compat instanceof OpenAiCompat => $model->compat->strictMode ?? false,
                $model->compat instanceof AnthropicMessagesCompat => $model->compat->strictTools ?? false,
                default => false,
            };

            $this->assertSame($expected, $actual, "{$model->provider}/{$model->id}");
        }
    }

    /**
     * Upstream's generator sets `forceAdaptiveThinking` on the Anthropic-API models whose id
     * `isAnthropicAdaptiveThinkingModel()` names, and on no other. pig decided this per request
     * from four id fragments, which missed Opus 4.6, Sonnet 4.6 and Opus 5 — all sent a token
     * budget they do not take.
     */
    public function testTheAnthropicModelsThatThinkAdaptivelySaySo(): void
    {
        $adaptive = [];

        foreach (Models::all() as $model) {
            if ($model->compat instanceof AnthropicMessagesCompat && $model->compat->forceAdaptiveThinking === true) {
                $adaptive[] = $model->id;
            }
        }

        foreach (['claude-opus-4-6', 'claude-opus-4-7', 'claude-opus-5', 'claude-sonnet-4-6', 'claude-sonnet-5', 'claude-fable-5-1'] as $id) {
            $this->assertContains($id, $adaptive);
        }

        foreach (['claude-opus-4-5', 'claude-sonnet-4-5', 'claude-haiku-4-5'] as $id) {
            $this->assertNotContains($id, $adaptive, 'budget thinking, as upstream');
        }
    }

    public function testOnlyTheProvidersThatCanBeTalkedToAreListed(): void
    {
        // Hand-written and not generated: which providers exist is a question about which
        // protocols are ported, which is the anchor's business and not models.dev's.
        $this->assertSame(
            [
                'anthropic',
                'openai',
                'google',
                'google-vertex',
                'cerebras',
                'groq',
                'mistral',
                'xai',
                'zai',
                'amazon-bedrock',
                'azure',
                'openai-codex',
                'ant-ling',
                'baseten',
                'cloudflare-ai-gateway',
                'cloudflare-workers-ai',
                'deepseek',
                'fireworks',
                'google-ai-ultra',
                'huggingface',
                'kimi-coding',
                'meta',
                'minimax',
                'minimax-cn',
                'moonshotai',
                'moonshotai-cn',
                'nvidia',
                'opencode',
                'opencode-go',
                'openrouter',
                'qwen-token-plan',
                'qwen-token-plan-cn',
                'qwen-token-plan-individual',
                'qwen-token-plan-individual-cn',
                'together',
                'vercel-ai-gateway',
                'xiaomi',
                'xiaomi-token-plan-ams',
                'xiaomi-token-plan-cn',
                'xiaomi-token-plan-sgp',
                'zai-coding-cn',
                'github-copilot',
            ],
            Models::providers(),
        );
    }

    public function testVertexRowsAreUpstreamsCatalogueRows(): void
    {
        // Pinned from upstream's published catalogue (`google-vertex.json`, pi-ai 1.1.0): the base
        // URL is the location template the provider fills. models.dev dropped the Gemini 2.5 rows
        // (December 2026), so the row checked is 3.5 Flash Lite.
        $model = Models::find(Models::GOOGLE_VERTEX, 'gemini-3.5-flash-lite');

        $this->assertNotNull($model);
        $this->assertSame(Api::GoogleVertex, $model->api);
        $this->assertSame('https://{location}-aiplatform.googleapis.com', $model->baseUrl);
        $this->assertSame([0.3, 2.5, 0.03, 0.0], [$model->pricing->input, $model->pricing->output, $model->pricing->cacheRead, $model->pricing->cacheWrite]);
        $this->assertSame(['images' => ['resize' => ['maxWidth' => 2000, 'maxHeight' => 2000, 'maxBytes' => 4_718_592, 'jpegQuality' => 80]]], $model->inputLimits);
        $this->assertCount(14, self::of(Models::GOOGLE_VERTEX));
    }

    public function testBedrockRowsAreUpstreamsCatalogueRows(): void
    {
        // Pinned from upstream's published catalogue (`amazon-bedrock.json`, pi-ai 1.1.0), as models.dev
        // lists Bedrock at the last `generate-models.php` (five new regional/global profiles in December 2026).
        $this->assertCount(211, self::of(Models::AMAZON_BEDROCK));

        $opus = Models::find(Models::AMAZON_BEDROCK, 'global.anthropic.claude-opus-4-6-v1');
        $this->assertNotNull($opus);
        $this->assertSame(Api::BedrockConverseStream, $opus->api);
        $this->assertSame('https://bedrock-runtime.us-east-1.amazonaws.com', $opus->baseUrl);
        $this->assertInstanceOf(BedrockCompat::class, $opus->compat);
        $this->assertTrue($opus->compat->supportsStrictMode);
        // `applyThinkingLevelMetadata()`: Opus 4.6 takes adaptive thinking up to `max`.
        $this->assertSame('max', $opus->thinkingLevelMap['max'] ?? null);
        $this->assertSame(['images' => ['maxPerMessage' => 20, 'resize' => ['maxWidth' => 2000, 'maxHeight' => 2000, 'maxBytes' => 4_718_592, 'jpegQuality' => 80]]], $opus->inputLimits);

        // `getBedrockBaseUrl()`: an `eu.` profile is served from Frankfurt.
        $eu = Models::find(Models::AMAZON_BEDROCK, 'eu.anthropic.claude-opus-4-6-v1');
        $this->assertNotNull($eu);
        $this->assertSame('https://bedrock-runtime.eu-central-1.amazonaws.com', $eu->baseUrl);

        // Without `structured_output` there is no compat at all.
        $nova = Models::find(Models::AMAZON_BEDROCK, 'amazon.nova-pro-v1:0');
        $this->assertNotNull($nova);
        $this->assertNull($nova->compat);
        $this->assertSame([], $nova->thinkingLevelMap);

        // The tier upstream's catalogue carries.
        $haiku = Models::find(Models::AMAZON_BEDROCK, 'anthropic.claude-haiku-5-5');
        $this->assertNotNull($haiku);
        $this->assertCount(1, $haiku->pricing->tiers);
        $this->assertSame(100_000, $haiku->pricing->tiers[0]->inputTokensAbove);

        // `BEDROCK_INFERENCE_PROFILE_ONLY_MODEL_IDS`.
        $this->assertNull(Models::find(Models::AMAZON_BEDROCK, 'anthropic.claude-opus-5'));
    }

    public function testAzureRowsAreUpstreamsCatalogueRows(): void
    {
        // Pinned from upstream's published catalogue (`azure.json`, pi-ai 1.1.0): OpenAI's Responses
        // rows cloned before the metadata — no strict mode, no tool search, no models.dev efforts — with
        // OpenAI's long-context tier (#11949), at Azure's larger window for the ids it names, and no
        // base URL.
        // Less the models models.dev has since retired, plus GPT-6.1 Terra (upstream 363ad78), less
        // `gpt-5-chat-latest` (upstream #12450).
        $this->assertCount(39, self::of(Models::AZURE));
        $this->assertNull(Models::find(Models::AZURE, 'gpt-5-chat-latest'));
        $this->assertNull(Models::find('openai', 'gpt-5-chat-latest'));

        $gpt = Models::find(Models::AZURE, 'gpt-5.5');
        $this->assertNotNull($gpt);
        $this->assertSame(Api::AzureOpenAiResponses, $gpt->api);
        $this->assertSame('', $gpt->baseUrl);
        $this->assertSame(1_050_000, $gpt->contextWindow);
        $this->assertCount(1, $gpt->pricing->tiers);
        $this->assertSame(272_000, $gpt->pricing->tiers[0]->inputTokensAbove);
        $this->assertSame(Models::find('openai', 'gpt-5.5')?->pricing->tiers[0]->input, $gpt->pricing->tiers[0]->input);
        $this->assertSame(['off' => null, 'xhigh' => 'xhigh'], $gpt->thinkingLevelMap);
        $this->assertInstanceOf(OpenAiCompat::class, $gpt->compat);
        $this->assertTrue($gpt->compat->grammarTools);
        $this->assertNull($gpt->compat->strictMode);
        $this->assertNull($gpt->compat->supportsToolSearch);

        // GPT-6's arm covers the Azure API too.
        $this->assertSame(
            ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'],
            Models::find(Models::AZURE, 'gpt-6-sol')?->thinkingLevelMap,
        );
        $this->assertNull(Models::find(Models::AZURE, 'o3')?->compat);

        // DeepSeek V4 Pro on Chat Completions, under Azure's compat and Azure's level map.
        $deepseek = Models::find(Models::AZURE, 'deepseek-v4-pro');
        $this->assertNotNull($deepseek);
        $this->assertSame(Api::OpenAiCompletions, $deepseek->api);
        $this->assertSame([1.925, 3.828, 0.165, 0.0], [$deepseek->pricing->input, $deepseek->pricing->output, $deepseek->pricing->cacheRead, $deepseek->pricing->cacheWrite]);
        $this->assertSame(['minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null], $deepseek->thinkingLevelMap);
        $this->assertInstanceOf(OpenAiCompat::class, $deepseek->compat);
        $this->assertSame(
            [false, true, true, 'openai', false, true],
            [$deepseek->compat->developerRole, $deepseek->compat->reasoningContentOnAssistantMessages, $deepseek->compat->strictMode, $deepseek->compat->thinkingFormat, $deepseek->compat->supportsLongCacheRetention, $deepseek->compat->supportsMidConvoSystemMessages],
        );

        // `MODELS_DEV_OPENAI_UNSUPPORTED_MODEL_IDS`: neither OpenAI nor its clone offers the alias.
        $this->assertNull(Models::find('openai', 'gpt-5.6'));
        $this->assertNull(Models::find(Models::AZURE, 'gpt-5.6'));
    }

    public function testCodexRowsAreUpstreamsCatalogueRows(): void
    {
        // Pinned from upstream's published catalogue (`openai-codex.json`, pi-ai 1.1.0), less the two
        // models the backend rejects for ChatGPT accounts (#11173), plus GPT-6.1 Terra (363ad78) and
        // GPT-6.2 Astra and Sol (e56d35ce).
        $this->assertCount(10, self::of(Models::OPENAI_CODEX));

        $luna = Models::find(Models::OPENAI_CODEX, 'gpt-5.6-luna');
        $this->assertNotNull($luna);
        $this->assertSame(Api::OpenAiCodexResponses, $luna->api);
        $this->assertSame('https://chatgpt.com/backend-api', $luna->baseUrl);
        $this->assertSame([272_000, 128_000], [$luna->contextWindow, $luna->maxTokens]);
        $this->assertSame(['xhigh' => 'xhigh', 'max' => 'max', 'minimal' => 'low'], $luna->thinkingLevelMap);
        $this->assertInstanceOf(OpenAiCompat::class, $luna->compat);
        $this->assertSame([true, true, true, true], [$luna->compat->grammarTools, $luna->compat->supportsAdditionalTools, $luna->compat->supportsToolSearch, $luna->compat->supportsMidConvoSystemMessages]);

        // Upstream #11173: the Codex backend rejects GPT-5.5 and GPT-5.3 Codex Spark for ChatGPT
        // accounts, so neither is offered.
        $this->assertNull(Models::find(Models::OPENAI_CODEX, 'gpt-5.5'));
        $this->assertNull(Models::find(Models::OPENAI_CODEX, 'gpt-5.3-codex-spark'));

        // Upstream #10840: GPT-6.1 Sol takes the 500k window `/backend-api/codex/models` reports.
        $sol = Models::find(Models::OPENAI_CODEX, 'gpt-6.1-sol');
        $this->assertSame([500_000, 128_000], [$sol?->contextWindow, $sol?->maxTokens]);

        $this->assertSame(
            ['off' => null, 'minimal' => 'low', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'],
            Models::find(Models::OPENAI_CODEX, 'gpt-6-astra')?->thinkingLevelMap,
        );
    }

    /**
     * Upstream e56d35ce and cead615b: GPT-6.2 Astra and Sol on `openai`, `azure` and `openai-codex` at
     * OpenAI's prices with the long-context tier, tool search, additional tools and mid-conversation
     * effort; both reject `none` and `minimal`, so no off. Azure serves 1.05M, Codex the window its
     * `/backend-api/codex/models` reports (500K Sol, 272K Astra). And #12269: Codex's GPT-6 take effort
     * changes as `configuration_update` items too.
     */
    public function testGpt62IsOfferedByOpenAiAzureAndCodexWithoutOff(): void
    {
        $prices = [
            'gpt-6.2-astra' => new Pricing(8.0, 40.0, 0.4, 10.0, [new ModelCostTier(272_000, 16.0, 60.0, 0.8, 20.0)]),
            'gpt-6.2-sol' => new Pricing(2.0, 10.0, 0.1, 2.5, [new ModelCostTier(272_000, 4.0, 15.0, 0.2, 5.0)]),
        ];

        foreach ($prices as $id => $pricing) {
            foreach (['openai' => ['low', 'medium', 'high', 'xhigh', 'max'], Models::AZURE => ['low', 'medium', 'high', 'xhigh', 'max'], Models::OPENAI_CODEX => ['minimal', 'low', 'medium', 'high', 'xhigh', 'max']] as $provider => $levels) {
                $model = Models::find($provider, $id);
                $this->assertNotNull($model, "{$provider}/{$id}");
                $this->assertSame($levels, $model->supportedThinkingLevels(), "{$provider}/{$id}");
                $this->assertArrayHasKey('off', $model->thinkingLevelMap, "{$provider}/{$id}");
                $this->assertNull($model->thinkingLevelMap['off'], "{$provider}/{$id}");
                $this->assertEquals($pricing, $model->pricing, "{$provider}/{$id}");
            }

            $this->assertSame(272_000, Models::find('openai', $id)?->contextWindow);
            $this->assertSame(1_050_000, Models::find(Models::AZURE, $id)?->contextWindow);

            foreach (['openai', Models::OPENAI_CODEX] as $provider) {
                $compat = Models::find($provider, $id)?->compat;
                $this->assertInstanceOf(OpenAiCompat::class, $compat);
                $this->assertSame([true, true, true], [$compat->supportsToolSearch, $compat->supportsAdditionalTools, $compat->supportsMidConvoEffort], "{$provider}/{$id}");
            }
        }

        $this->assertSame(500_000, Models::find(Models::OPENAI_CODEX, 'gpt-6.2-sol')?->contextWindow);
        $this->assertSame(272_000, Models::find(Models::OPENAI_CODEX, 'gpt-6.2-astra')?->contextWindow);

        // The rest of GPT-6 on Azure is 1.05M too, and Codex's GPT-6 take `configuration_update` items.
        foreach (['gpt-6-astra', 'gpt-6-luna', 'gpt-6-sol', 'gpt-6.1-sol', 'gpt-6.1-terra'] as $id) {
            $this->assertSame(1_050_000, Models::find(Models::AZURE, $id)?->contextWindow, $id);
            $this->assertTrue(Models::find(Models::OPENAI_CODEX, $id)?->compat?->supportsMidConvoEffort, $id);
        }

        $this->assertNull(Models::find(Models::OPENAI_CODEX, 'gpt-5.6-sol')?->compat?->supportsMidConvoEffort);
    }

    public function testGpt61TerraIsOfferedByOpenAiAzureAndCodexWithOffButNotMinimal(): void
    {
        // Upstream 363ad78: official pricing ($1 input, $0.05 cached, $1.25 cache writes, $5 output,
        // a long-context tier past 272k), tool search, additional tools and mid-conversation effort
        // as for GPT-6.1 Sol. "Unlike Sol it accepts reasoning.effort "none", so off is supported;
        // both reject "minimal"" — Codex sends its `minimal` as `low`. Codex serves it at 500k.
        foreach ([Models::OPENAI_CODEX, 'openai', Models::AZURE] as $provider) {
            $model = Models::find($provider, 'gpt-6.1-terra');
            $this->assertNotNull($model, $provider);
            $this->assertArrayHasKey('minimal', $model->thinkingLevelMap, $provider);
            $this->assertSame('none', $model->thinkingLevelMap['off'], $provider);
            $this->assertSame($provider === Models::OPENAI_CODEX ? 'low' : null, $model->thinkingLevelMap['minimal'], $provider);
            $this->assertTrue($model->hasThinkingLevel('xhigh'), $provider);
            $this->assertTrue($model->hasThinkingLevel('max'), $provider);
        }

        foreach (['openai' => 272_000, Models::OPENAI_CODEX => 500_000] as $provider => $window) {
            $model = Models::find($provider, 'gpt-6.1-terra');
            $this->assertSame([$window, 128_000], [$model?->contextWindow, $model?->maxTokens], $provider);
            $this->assertEquals(new Pricing(1.0, 5.0, 0.05, 1.25, [new ModelCostTier(272_000, 2.0, 7.5, 0.1, 2.5)]), $model->pricing, $provider);
            $this->assertInstanceOf(OpenAiCompat::class, $model->compat);
            $this->assertSame([true, true, true], [$model->compat->supportsToolSearch, $model->compat->supportsAdditionalTools, $model->compat->supportsMidConvoSystemMessages], $provider);
        }

        $this->assertTrue(Models::find('openai', 'gpt-6.1-terra')?->compat?->supportsMidConvoEffort);
        // "does not enable cache warming from the documented TTL alone".
        $this->assertNull(Models::find('openai', 'gpt-6.1-terra')?->promptCache);
    }

    public function testTheCatalogueProvidersRowsAreUpstreamsCatalogueRows(): void
    {
        // Pinned from upstream's published catalogue (`@earendil-works/pi-ai` 1.1.0, one `<provider>.json`
        // each): the 27 providers on the APIs pig speaks, compared field by field — compat, level map
        // in its order, image limits, headers, tiers — when the rows were written. Row counts are
        // the catalogues' to change on every regeneration, so each provider is only required to
        // have rows.
        foreach ([
            'ant-ling', 'baseten', 'cloudflare-ai-gateway', 'cloudflare-workers-ai', 'deepseek', 'fireworks', 'huggingface',
            'kimi-coding', 'meta', 'minimax', 'minimax-cn', 'moonshotai', 'moonshotai-cn', 'nvidia', 'opencode',
            'opencode-go', 'openrouter', 'qwen-token-plan', 'qwen-token-plan-cn', 'qwen-token-plan-individual',
            'qwen-token-plan-individual-cn', 'together', 'vercel-ai-gateway', 'xiaomi', 'xiaomi-token-plan-ams', 'xiaomi-token-plan-cn',
            'xiaomi-token-plan-sgp', 'zai-coding-cn',
        ] as $provider) {
            $this->assertNotEmpty(self::of($provider), $provider);
        }

        // DeepSeek's hand-written rows: `deepseekCompat` under what the generator detects, V4 Pro
        // taking plain system text mid-conversation, Flash's own map and Pro's from the V4 rule.
        $pro = Models::find('deepseek', 'deepseek-v4-pro');
        $this->assertNotNull($pro);
        $this->assertSame('https://api.deepseek.com', $pro->baseUrl);
        $this->assertEquals(new OpenAiCompat(
            store: false,
            developerRole: false,
            maxTokensField: 'max_tokens',
            reasoningContentOnAssistantMessages: true,
            strictMode: true,
            thinkingFormat: 'deepseek',
            supportsMidConvoSystemMessages: true,
        ), $pro->compat);
        $this->assertSame(['minimal' => null, 'low' => null, 'medium' => null, 'high' => 'high', 'max' => 'max'], $pro->thinkingLevelMap);
        $this->assertSame(['minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'max' => 'max'], Models::find('deepseek', 'deepseek-flash')?->thinkingLevelMap);
        $this->assertSame('deepseek', Models::get('deepseek-v4-pro')?->provider);

        // Upstream #11800: Ant Ling's models.dev rows, "so expose only off and high", on the
        // `deepseek` format, "which sends `thinking: { type }`".
        $ling = Models::find('ant-ling', 'Ling-3.1-flash');
        $this->assertNotNull($ling);
        $this->assertSame(['off' => 'off', 'minimal' => null, 'low' => null, 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => null], $ling->thinkingLevelMap);
        $this->assertInstanceOf(OpenAiCompat::class, $ling->compat);
        $this->assertSame('deepseek', $ling->compat->thinkingFormat);
        $this->assertNull(Models::find('ant-ling', 'Ring-2.6-1T'));

        // NVIDIA's header on every row.
        foreach (self::of('nvidia') as $model) {
            $this->assertSame(['NVCF-POLL-SECONDS' => '3600'], $model->headers, $model->id);
        }

        // Kimi For Coding on Chat Completions at `/coding/v1` (upstream #10720): the K3-style models
        // take `reasoning_effort`, replay reasoning, and take tools in a later system message;
        // Highspeed takes system text only. Every one is always-thinking.
        $kimi = Models::find('kimi-coding', 'kimi-for-coding');
        $this->assertNotNull($kimi);
        $this->assertSame([Api::OpenAiCompletions, 'https://api.kimi.com/coding/v1'], [$kimi->api, $kimi->baseUrl]);
        $this->assertInstanceOf(OpenAiCompat::class, $kimi->compat);
        $this->assertSame(
            [false, false, true, 'max_tokens', true, false, 'openai', true, true],
            [$kimi->compat->store, $kimi->compat->developerRole, $kimi->compat->reasoningEffort, $kimi->compat->maxTokensField, $kimi->compat->reasoningContentOnAssistantMessages, $kimi->compat->strictMode, $kimi->compat->thinkingFormat, $kimi->compat->supportsMidConvoSystemMessages, $kimi->compat->supportsMidConvoToolAdditions],
        );
        $this->assertArrayHasKey('off', $kimi->thinkingLevelMap);
        $this->assertNull($kimi->thinkingLevelMap['off']);
        $highspeed = Models::find('kimi-coding', 'kimi-for-coding-highspeed');
        $this->assertInstanceOf(OpenAiCompat::class, $highspeed?->compat);
        $this->assertSame(['deepseek', false, true, null], [$highspeed->compat->thinkingFormat, $highspeed->compat->reasoningEffort, $highspeed->compat->supportsMidConvoSystemMessages, $highspeed->compat->supportsMidConvoToolAdditions]);
        $this->assertSame(['off' => null], $highspeed->thinkingLevelMap);

        // OpenRouter's Claudes on its Messages endpoint, the rest on Chat Completions.
        $this->assertSame([Api::AnthropicMessages, 'https://openrouter.ai/api'], [Models::find('openrouter', 'anthropic/claude-opus-4.8')?->api, Models::find('openrouter', 'anthropic/claude-opus-4.8')?->baseUrl]);
        $this->assertSame('https://openrouter.ai/api/v1', Models::find('openrouter', 'auto')?->baseUrl);

        // Vercel's: every one on Messages, replaying empty signatures.
        foreach (self::of('vercel-ai-gateway') as $model) {
            $this->assertSame(Api::AnthropicMessages, $model->api);
            $this->assertInstanceOf(AnthropicMessagesCompat::class, $model->compat);
            $this->assertTrue($model->compat->allowEmptySignature, $model->id);
        }

        // OpenCode Zen's Responses models: no session id in the body, and OpenAI's grammar tools and
        // transcript additions passed through for the ids that take them — GPT-5.5 mid-conversation
        // system messages only, since it takes no `additional_tools` (upstream #11415).
        $gpt = Models::find('opencode', 'gpt-5.5');
        $this->assertNotNull($gpt);
        $this->assertSame([Api::OpenAiResponses, 'https://opencode.ai/inference/openai/v1'], [$gpt->api, $gpt->baseUrl]);
        $this->assertEquals(new OpenAiCompat(grammarTools: true, sessionAffinityFormat: 'openai-nosession', supportsMidConvoSystemMessages: true), $gpt->compat);
        $sol = Models::find('opencode', 'gpt-6.1-sol');
        $this->assertNotNull($sol);
        $this->assertEquals(new OpenAiCompat(grammarTools: true, sessionAffinityFormat: 'openai-nosession', supportsMidConvoSystemMessages: true, supportsAdditionalTools: true), $sol->compat);
        $this->assertSame([Api::AnthropicMessages, 'https://opencode.ai/inference/go/anthropic'], [Models::find('opencode-go', 'qwen3.8-flash')?->api, Models::find('opencode-go', 'qwen3.8-flash')?->baseUrl]);
        // OpenCode Go no longer lists MiniMax M2.7, whose rule sent it to Anthropic Messages; M3 is there.
        $this->assertSame([Api::AnthropicMessages, 'https://opencode.ai/inference/go/anthropic'], [Models::find('opencode-go', 'minimax-m3')?->api, Models::find('opencode-go', 'minimax-m3')?->baseUrl]);
        // `OPENCODE_OPENAI_COMPLETIONS_LONG_CACHE_RETENTION_UNSUPPORTED_MODELS`: no
        // `prompt_cache_retention` for these, DeepSeek V4.1 Flash (renamed from V4 Flash, which OpenCode
        // no longer lists) included.
        foreach (['deepseek-v4.1-flash', 'deepseek-v4-pro', 'minimax-m2.7'] as $id) {
            $compat = Models::find('opencode', $id)?->compat;
            $this->assertInstanceOf(OpenAiCompat::class, $compat, $id);
            $this->assertFalse($compat->supportsLongCacheRetention, $id);
        }

        // The protocol-specific endpoints (upstream #11434), one per API.
        foreach (['opencode' => 'https://opencode.ai/inference', 'opencode-go' => 'https://opencode.ai/inference/go'] as $provider => $root) {
            foreach (self::of($provider) as $model) {
                $this->assertSame(match ($model->api) {
                    Api::AnthropicMessages => "{$root}/anthropic",
                    Api::GoogleGenerativeAi => "{$root}/google/v1beta",
                    default => "{$root}/openai/v1",
                }, $model->baseUrl, "{$provider}/{$model->id}");
            }
        }

        // Meta's own, on the Responses API.
        $this->assertSame([Api::OpenAiResponses, 'https://api.meta.ai/v1'], [Models::find('meta', 'muse-spark-1.3')?->api, Models::find('meta', 'muse-spark-1.3')?->baseUrl]);
    }

    /**
     * Upstream's `fireworks-model-generation.test.ts`, which runs its generator over a models.dev of
     * Fireworks models with these reasoning options and reads the catalogue it writes. Here the two
     * halves pig splits that into: the row `scripts/generate-models.php` writes for each — its
     * `effortLevelMap` (`getEffortThinkingLevelMap()` of the options) and the toggle/effort flags, as
     * `GenerateModelsTest` checks — and the model `BuiltinCatalog` makes of the row.
     */
    public function testFireworksCombinesModelsDevsEffortAndToggleWithNarrowCorrections(): void
    {
        $effort = static fn (array $values): array => [
            'off' => in_array('none', $values, true) ? 'none' : null,
            ...array_combine(['minimal', 'low', 'medium', 'high', 'xhigh', 'max'], array_map(
                static fn (string $level): ?string => in_array($level, $values, true) ? $level : null,
                ['minimal', 'low', 'medium', 'high', 'xhigh', 'max'],
            )),
        ];
        $model = static function (string $id, array $row): Model {
            $build = new \ReflectionMethod(BuiltinCatalog::class, 'catalogueModel');

            return $build->invoke(null, 'fireworks', "accounts/fireworks/models/{$id}", ['Model', Api::AnthropicMessages, 262_144, 131_072, true, false, 0.0, 0.0, 0.0, 0.0, ...$row]);
        };
        $deepSeek = ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max'];
        $qwen = ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => null, 'xhigh' => 'xhigh', 'max' => null];

        // "combines upstream effort and toggle metadata with narrow corrections"
        foreach (['deepseek-v4-flash-0731' => ['low', 'high', 'max'], 'deepseek-v4-flash-vision-exp' => ['low', 'high', 'max'], 'deepseek-v4-pro-0813' => ['high', 'max']] as $id => $values) {
            $this->assertSame($deepSeek, $model($id, ['effortLevelMap' => $effort($values), 'supportsToggle' => true, 'supportsEffort' => true])->thinkingLevelMap, $id);
        }

        $this->assertSame($qwen, $model('qwen3p8-max', ['supportsToggle' => true])->thinkingLevelMap);
        $this->assertSame($qwen, $model('qwen3p8-2p4t-a95b', ['effortLevelMap' => $effort(['low', 'medium', 'xhigh']), 'supportsEffort' => true])->thinkingLevelMap);

        $kimi = $model('kimi-k2p6', ['supportsToggle' => true]);
        $this->assertSame([], $kimi->thinkingLevelMap);
        $this->assertInstanceOf(AnthropicMessagesCompat::class, $kimi->compat);
        $this->assertNull($kimi->compat->forceAdaptiveThinking);
        $this->assertTrue($kimi->compat->allowEmptySignature);

        // "automatically sends native effort for newly cataloged Messages models"
        $new = $model('new-reasoner', ['effortLevelMap' => $effort(['low', 'max']), 'supportsToggle' => true, 'supportsEffort' => true]);
        $this->assertInstanceOf(AnthropicMessagesCompat::class, $new->compat);
        $this->assertTrue($new->compat->forceAdaptiveThinking);
        $this->assertSame(['off', 'low', 'max'], $new->supportedThinkingLevels());

        // "does not infer adaptive thinking from toggle, budget, or missing metadata"
        foreach (['toggle-only' => ['supportsToggle' => true], 'budget-only' => [], 'missing-metadata' => []] as $id => $row) {
            $plain = $model($id, $row);
            $this->assertInstanceOf(AnthropicMessagesCompat::class, $plain->compat);
            $this->assertNull($plain->compat->forceAdaptiveThinking, $id);
            $this->assertSame([], $plain->thinkingLevelMap, $id);
        }

        // "prefers updated upstream efforts over fixed maps and the Qwen fallback"
        $this->assertSame(
            ['off' => null, 'minimal' => null, 'low' => null, 'medium' => null, 'high' => 'high', 'xhigh' => null, 'max' => 'max'],
            $model('deepseek-v4-flash-0731', ['effortLevelMap' => $effort(['high', 'max']), 'supportsEffort' => true])->thinkingLevelMap,
        );
        $this->assertSame(
            ['off' => 'none', 'minimal' => null, 'low' => null, 'medium' => 'medium', 'high' => null, 'xhigh' => 'xhigh', 'max' => null],
            $model('qwen3p8-max', ['effortLevelMap' => $effort(['medium', 'xhigh']), 'supportsToggle' => true, 'supportsEffort' => true])->thinkingLevelMap,
        );
    }

    public function testAProxiedClaudeThatThinksAdaptivelyOnlyByItsIdTakesNoModelsDevEfforts(): void
    {
        // Upstream asks `supportsDirectReasoningEffort()` before `applyThinkingLevelMetadata()` writes
        // `forceAdaptiveThinking` from the id, so an OpenCode or OpenRouter Claude keeps the id rules'
        // map alone — the published catalogue's `claude-opus-4-6` on OpenCode is `{max: "max"}`.
        $build = new \ReflectionMethod(BuiltinCatalog::class, 'catalogueModel');
        $opus = $build->invoke(null, 'opencode', 'claude-opus-4-6', ['Claude Opus 4.6', Api::AnthropicMessages, 1_000_000, 128_000, true, true, 5.0, 25.0, 0.5, 6.25,
            'effortLevelMap' => ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => 'max']]);

        $this->assertSame(['max' => 'max'], $opus->thinkingLevelMap);
        $this->assertInstanceOf(AnthropicMessagesCompat::class, $opus->compat);
        $this->assertTrue($opus->compat->forceAdaptiveThinking);
    }

    public function testAResoldIdOfTheCatalogueProvidersIsItsMakersOnlyBare(): void
    {
        // `RESOLD`: the gateways, hosts, Token Plans and China endpoints serve the makers' ids, and a
        // bare id is the maker's.
        $this->assertSame('moonshotai', Models::get('kimi-k2.6')?->provider);
        $this->assertSame('zai', Models::get('glm-5.3')?->provider);
        $this->assertSame('xiaomi', Models::get('mimo-v2.6-pro')?->provider);
        $this->assertSame('minimax', Models::get('MiniMax-M2.7')?->provider);
        $this->assertSame('openai', Models::get('gpt-5.5')?->provider);
        $this->assertSame('anthropic', Models::get('claude-opus-4-8')?->provider);
        $this->assertSame('openrouter', Models::find('openrouter', 'moonshotai/kimi-k2.6')?->provider);
        $this->assertSame('moonshotai-cn', Models::find('moonshotai-cn', 'kimi-k2.6')?->provider);
    }

    public function testAProviderAndIdTogetherFindExactlyOneModel(): void
    {
        $groq = self::anyFrom('groq');

        $this->assertSame($groq->id, Models::find('groq', $groq->id)?->id);
        $this->assertNull(Models::find('anthropic', $groq->id));
    }

    public function testOpenAisOwnModelsSpeakTheResponsesApi(): void
    {
        // The two OpenAI protocols are not interchangeable, and everything else in the table
        // that speaks `openai-completions` is a different company.
        foreach (self::of('openai') as $model) {
            $this->assertSame(Api::OpenAiResponses, $model->api, $model->id);
        }
    }

    public function testAnOpenAiCompatibleModelCarriesItsOwnEndpoint(): void
    {
        // Each of the three has an endpoint of its own; a shared default would send every one of
        // them to whichever was written first. (Mistral and xAI were the fourth and fifth until each
        // moved to the API upstream's provider serves — see `XaiResponsesTest` and the next test.)
        $urls = [];

        foreach (['cerebras', 'groq', 'zai'] as $provider) {
            $model = self::anyFrom($provider);

            $this->assertSame(Api::OpenAiCompletions, $model->api, $provider);
            $this->assertNotSame('', $model->baseUrl, $provider);

            $urls[$model->baseUrl] = true;
        }

        $this->assertCount(3, $urls, 'two of the compatible providers share a base URL');
    }

    public function testMistralsModelsSpeakMistralsOwnApiAsUpstreamsGeneratorRoutesThem(): void
    {
        // Upstream's generator: `api: "mistral-conversations"`, `baseUrl: "https://api.mistral.ai"`
        // on every Mistral model. pig used to send them to `/v1` on the OpenAI-compatible API,
        // with four Mistral rules upstream's completions provider no longer has.
        foreach (self::of('mistral') as $model) {
            $this->assertSame(Api::MistralConversations, $model->api, $model->id);
            $this->assertSame('https://api.mistral.ai', $model->baseUrl, $model->id);
            $this->assertNull($model->compat, $model->id);
        }

        // A reasoning model with verified efforts carries their map — `reasoning_effort` at run
        // time (`MistralTest` pins the `prompt_mode` arm for one without).
        $small = Models::find('mistral', 'mistral-small-latest');
        $this->assertNotNull($small);
        $this->assertSame('none', $small->thinkingLevelMap['off']);
        $this->assertSame('high', $small->thinkingLevelMap['high']);
    }

    public function testZaisModelsSayTheirThinkingFormatAndStreamTheirToolCalls(): void
    {
        // Upstream's `processZaiModels()` compat: no `developer` role, the `zai` thinking format,
        // and `zaiToolStream` for every model but the GLM-4.5 ones (no longer listed), whose endpoint
        // does not take `tool_stream`.
        $glm = Models::find('zai', 'glm-4.7');
        $this->assertNotNull($glm);
        $this->assertInstanceOf(OpenAiCompat::class, $glm->compat);
        $this->assertTrue($glm->compat->zaiToolStream);
        $this->assertSame('zai', $glm->compat->thinkingFormat);
        $this->assertFalse($glm->compat->developerRole);
        // No verified efforts on the row, so `reasoning_effort` stays off — written out, as the
        // generator writes detection's `false` into the compat (`applyOpenAICompletionsCompatMetadata()`).
        $this->assertFalse($glm->compat->reasoningEffort);
        $this->assertFalse($glm->compat->store);
        $this->assertSame('max_tokens', $glm->compat->maxTokensField);
    }

    public function testCostIsPerMillionTokens(): void
    {
        // Built here rather than taken from the table: the arithmetic is what is under test, and
        // a model priced by somebody else is a fixture that changes when they change their prices.
        $model = new Model(
            'priced',
            'Priced',
            Api::AnthropicMessages,
            'anthropic',
            'https://example.invalid',
            200_000,
            64_000,
            true,
            ['text'],
            new Pricing(3.0, 15.0, 0.3, 3.75),
        );

        $cost = Models::cost($model, new Usage(1_000_000, 1_000_000, 1_000_000, 1_000_000));

        $this->assertSame(3.0, $cost->input);
        $this->assertSame(15.0, $cost->output);
        $this->assertSame(0.3, $cost->cacheRead);
        $this->assertSame(3.75, $cost->cacheWrite);
        $this->assertSame(22.05, round($cost->total, 2));
    }

    public function testMidConversationTranscriptKeysFollowUpstreamsGenerator(): void
    {
        // `getAnthropicMessagesCompat()`: both keys for the `anthropic` provider's models that
        // `supportsAnthropicMidConvoSystemMessages()` names, and for `github-copilot`'s, which passes the
        // blocks through (upstream #12316); only the system-message key for `opencode`, which "rejects
        // `tool_addition`/`tool_removal` blocks"; neither elsewhere, and neither for an id the patterns
        // leave out.
        $both = AnthropicMessagesCompat::forBuiltIn('anthropic', 'claude-opus-4-8');
        $this->assertTrue($both?->supportsMidConvoSystemMessages);
        $this->assertTrue($both?->supportsMidConvoToolChanges);

        $copilot = AnthropicMessagesCompat::forBuiltIn('github-copilot', 'claude-opus-4.8');
        $this->assertTrue($copilot?->supportsMidConvoSystemMessages);
        $this->assertTrue($copilot?->supportsMidConvoToolChanges);
        $this->assertNull(AnthropicMessagesCompat::forBuiltIn('opencode', 'claude-opus-4-8')?->supportsMidConvoToolChanges);

        $this->assertNull(AnthropicMessagesCompat::forBuiltIn('openrouter', 'anthropic/claude-opus-4.8')?->supportsMidConvoSystemMessages);
        $this->assertNull(AnthropicMessagesCompat::forBuiltIn('anthropic', 'claude-opus-4-7')?->supportsMidConvoSystemMessages);
        $this->assertTrue(AnthropicMessagesCompat::forBuiltIn('anthropic', 'claude-fable-5-1-20260901')?->supportsMidConvoToolChanges);
        $this->assertTrue(AnthropicMessagesCompat::forBuiltIn('anthropic', 'claude-fable-5')?->supportsMidConvoSystemMessages);
        $this->assertNull(AnthropicMessagesCompat::forBuiltIn('anthropic', 'claude-sonnet-5')?->supportsMidConvoSystemMessages);

        // And the built-in table carries them.
        $this->assertTrue(Models::find(Models::ANTHROPIC, 'claude-opus-4-8')?->compat?->supportsMidConvoToolChanges);
    }

    public function testClaudeHaikuFiveFiveIsUpstreamsHandAddedRowWithItsLongPromptTier(): void
    {
        // Upstream's generator adds it "until models.dev includes it": "Prompts over 100k input
        // tokens are billed at 5x for the whole request."
        $model = Models::find(Models::ANTHROPIC, 'claude-haiku-5-5');

        $this->assertNotNull($model);
        $this->assertSame([1_000_000, 128_000, true], [$model->contextWindow, $model->maxTokens, $model->reasoning]);
        $this->assertEquals(
            new Pricing(0.1, 0.5, 0.01, 0.125, [new ModelCostTier(100_000, 0.5, 2.5, 0.05, 0.625)]),
            $model->pricing,
        );
        // The compat and the map every 5.5 model gets: adaptive, no temperature, managed effort,
        // strict tools, mid-conversation system messages and tool changes (upstream's generator
        // `supportsAnthropicMidConvoSystemMessages()`, added to pig's compat since), and the 5.5 map
        // with `off` left in: "Haiku 5.5 accepts disabled thinking" (upstream #10753).
        $this->assertEquals(new AnthropicMessagesCompat(
            forceAdaptiveThinking: true,
            strictTools: true,
            supportsTemperature: false,
            supportsMidConvoEffort: true,
            supportsMidConvoSystemMessages: true,
            supportsMidConvoToolChanges: true,
        ), $model->compat);
        $this->assertSame(
            ['minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max'],
            $model->thinkingLevelMap,
        );
    }

    public function testATierPricesTheWholeRequestOnceItsThresholdIsPassed(): void
    {
        // Upstream's `calculateCost()`: input + cache read + cache write picks the tier, the
        // highest threshold strictly exceeded wins, and its rates bill every token of the request.
        $model = Models::find(Models::ANTHROPIC, 'claude-haiku-5-5');
        $this->assertNotNull($model);

        $at = Models::cost($model, new Usage(100_000, 1_000_000));
        $this->assertEqualsWithDelta(0.01, $at->input, 1e-12, 'at the threshold: base rates');
        $this->assertEqualsWithDelta(0.5, $at->output, 1e-12);

        $past = Models::cost($model, new Usage(90_000, 1_000_000, 10_001));
        $this->assertEqualsWithDelta(0.045, $past->input, 1e-12, 'past it, counting the cache read: the tier');
        $this->assertEqualsWithDelta(2.5, $past->output, 1e-12);
        $this->assertEqualsWithDelta(0.05 * 10_001 / 1_000_000, $past->cacheRead, 1e-12);

        // A one-hour write is twice the tier's input rate, as it is twice the base one.
        $long = (new Usage(200_000, 0, 0, 1_000_000, cacheWrite1h: 1_000_000))->withCost($model);
        $this->assertEqualsWithDelta(1.0, $long->cost->cacheWrite, 1e-12);
    }

    public function testFableFiveMayFallBackToTheOpusModelsAndOpusFiveToNone(): void
    {
        // Upstream's `ANTHROPIC_ALLOWED_FALLBACK_MODELS`, priced from the fallbacks' own rows. Opus 5
        // is a managed-effort model, so only managed-effort fallbacks count, and Opus 4.8 is not one.
        $fable = Models::find(Models::ANTHROPIC, 'claude-fable-5');
        $this->assertInstanceOf(AnthropicMessagesCompat::class, $fable?->compat);
        $this->assertSame(
            [['anthropic', 'claude-opus-4-8'], ['anthropic', 'claude-opus-5']],
            array_map(static fn (array $f): array => [$f['provider'], $f['model']], $fable->compat->allowedFallbackModels ?? []),
        );
        $this->assertEquals(Models::find(Models::ANTHROPIC, 'claude-opus-5')?->pricing, $fable->compat->allowedFallbackModels[1]['cost']);

        $opus = Models::find(Models::ANTHROPIC, 'claude-opus-5');
        $this->assertInstanceOf(AnthropicMessagesCompat::class, $opus?->compat);
        $this->assertNull($opus->compat->allowedFallbackModels);
    }

    public function testOpenAiAndCopilotGptModelsCarryUpstreamsThinkingLevelMaps(): void
    {
        // Upstream's `applyThinkingLevelMetadata()` OpenAI arms. pig's OpenAI rows carried no map,
        // so `off` was offered on gpt-5 (which cannot be switched off) and xhigh came from an id
        // list that named three models.
        foreach ([
            ['openai', 'gpt-5', ['off' => null, 'minimal' => 'minimal', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
            ['openai', 'gpt-5.1', ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
            ['openai', 'gpt-5.2', ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
            ['openai', 'gpt-5.5', ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
            ['openai', 'gpt-5.5-pro', ['off' => null, 'minimal' => null, 'low' => null, 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => null]],
            ['openai', 'gpt-5.6-sol', ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
            ['openai', 'gpt-6-astra', ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
            ['openai', 'gpt-6-sol', ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
            ['openai', 'o3', ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null]],
            [Models::COPILOT, 'gpt-5.6-sol', ['off' => null, 'minimal' => 'low', 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
            [Models::COPILOT, 'gpt-6-sol', ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
            [Models::COPILOT, 'gpt-6.1-sol', ['off' => null, 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max']],
        ] as [$provider, $id, $map]) {
            $model = Models::find($provider, $id);
            $this->assertNotNull($model, "{$provider}/{$id}");
            $this->assertSame($map, $model->thinkingLevelMap, "{$provider}/{$id}");
        }

        // What the map is for: Copilot's GPT-6 offers xhigh, and gpt-5 does not offer off.
        $this->assertTrue(Models::find(Models::COPILOT, 'gpt-6-sol')?->supportsXhigh());
        $this->assertNotContains('off', Models::find('openai', 'gpt-5')?->supportedThinkingLevels() ?? []);
    }

    public function testTheOpenAiModelsThatChargeForCacheWritesTakeTheExplicitCacheMode(): void
    {
        // Upstream's `applyOpenAIExplicitPromptCacheMetadata()`: OpenAI's Responses models with a
        // cache-write price — GPT-5.6 and later — accept `prompt_cache_options`; older ones reject it.
        foreach (self::of('openai') as $model) {
            $this->assertInstanceOf(OpenAiCompat::class, $model->compat);
            $this->assertSame(
                $model->pricing->cacheWrite > 0 ? true : null,
                $model->compat->supportsExplicitPromptCacheMode,
                $model->id,
            );
        }
    }

    public function testOpenAisLongContextModelsStopAt272kAndPriceWhatIsPastIt(): void
    {
        // Upstream's generator: "Keep direct OpenAI requests in the short-context pricing tier by
        // default" — `OPENAI_SHORT_CONTEXT_CAPPED_MODEL_IDS` get a 272,000 window. A window is where
        // compaction fires, so pig used to let a gpt-5.5 conversation grow to 1,050,000 tokens and
        // bill every turn past 272k at the long-context rate, which no row of the table recorded.
        foreach (['gpt-5.4', 'gpt-5.5', 'gpt-5.6-sol', 'gpt-5.6-terra', 'gpt-5.6-luna', 'gpt-6-astra', 'gpt-6-sol', 'gpt-6-luna', 'gpt-6.1-sol', 'gpt-6.1-terra'] as $id) {
            $model = Models::find('openai', $id);
            $this->assertNotNull($model, $id);
            $this->assertSame(272_000, $model->contextWindow, $id);
            $this->assertSame(128_000, $model->maxTokens, $id);
            // `withOpenAiLongContextPricing()`: one tier past 272k, input and cache at twice the
            // base and output at one and a half times.
            $this->assertEquals([new ModelCostTier(
                272_000,
                round($model->pricing->input * 2, 6),
                round($model->pricing->output * 1.5, 6),
                round($model->pricing->cacheRead * 2, 6),
                round($model->pricing->cacheWrite * 2, 6),
            )], $model->pricing->tiers, $id);
        }

        // The two Pro models keep their window and get the tier; `OPENAI_STANDARD_COSTS` is the base
        // for the GPT-5.6 and GPT-6 rows.
        $pro = Models::find('openai', 'gpt-5.5-pro');
        $this->assertSame(1_050_000, $pro?->contextWindow);
        $this->assertEquals([new ModelCostTier(272_000, 60.0, 270.0, 0.0, 0.0)], $pro->pricing->tiers);
        $this->assertEquals(new Pricing(4.0, 20.0, 0.4, 5.0, [new ModelCostTier(272_000, 8.0, 30.0, 0.8, 10.0)]), Models::find('openai', 'gpt-5.6-sol')?->pricing);

        // "models.dev reports gpt-5-pro output as 272000 (a duplicate of the input sub-limit); the
        // actual max output is 128000."
        $this->assertSame(128_000, Models::find('openai', 'gpt-5-pro')?->maxTokens);

        // The cap is OpenAI's own endpoint only: Copilot resells GPT-6 Sol at its own window.
        $this->assertGreaterThan(272_000, Models::find(Models::COPILOT, 'gpt-6-sol')?->contextWindow ?? 0);

        // And the long-context rate applies to a whole request past the threshold.
        $gpt55 = Models::find('openai', 'gpt-5.5');
        $this->assertNotNull($gpt55);
        $this->assertEqualsWithDelta(272_000 * 5.0 / 1_000_000, Models::cost($gpt55, new Usage(272_000, 0))->input, 1e-9);
        $this->assertEqualsWithDelta(272_001 * 10.0 / 1_000_000, Models::cost($gpt55, new Usage(272_001, 0))->input, 1e-9);
    }

    public function testImageLimitsAndPromptCacheLifetimesAreWrittenAsUpstreamsGeneratorWritesThem(): void
    {
        // `applyImageInputMetadata()`: per-provider limits for a model that takes images, the
        // 2000px / 4.5 MiB / q80 resize on every one, nothing on a text-only model.
        $resize = ['maxWidth' => 2000, 'maxHeight' => 2000, 'maxBytes' => 4_718_592, 'jpegQuality' => 80];

        $this->assertSame(
            ['maxRequestBytes' => 33_554_432, 'images' => ['maxPerRequest' => 100, 'resize' => $resize]],
            Models::find(Models::ANTHROPIC, 'claude-haiku-4-5')?->inputLimits,
            'Anthropic at a 200,000 window: 100 images a request',
        );
        $this->assertSame(
            ['maxRequestBytes' => 33_554_432, 'images' => ['maxPerRequest' => 600, 'resize' => $resize]],
            Models::find(Models::ANTHROPIC, 'claude-opus-4-8')?->inputLimits,
            'and 600 at any other',
        );
        $this->assertSame(
            ['maxRequestBytes' => 536_870_912, 'images' => ['maxPerRequest' => 1500, 'resize' => $resize]],
            Models::find('openai', 'gpt-5.5')?->inputLimits,
        );
        $this->assertSame(
            ['maxRequestBytes' => 20_971_520, 'images' => ['maxPerRequest' => 3600, 'resize' => $resize]],
            Models::find('google', 'gemini-2.5-pro')?->inputLimits,
        );
        // A provider with no limits of its own still gets the resize profile.
        $this->assertSame(['images' => ['resize' => $resize]], Models::find(Models::COPILOT, 'gpt-6-sol')?->inputLimits);

        foreach (Models::all() as $model) {
            if (!$model->acceptsImages()) {
                $this->assertNull($model->inputLimits, "{$model->provider}/{$model->id} takes no images");
            }
        }

        // `applyPromptCacheMetadata()`: direct Anthropic, five minutes and an hour, and Copilot's Claude,
        // measured to keep the same lifetimes (upstream #12316) — no OpenAI lifetimes, and no other
        // proxy's cache is assumed to behave the same.
        foreach (Models::all() as $model) {
            $this->assertSame(
                $model->provider === Models::ANTHROPIC || ($model->provider === Models::COPILOT && $model->api === Api::AnthropicMessages) ? ['short' => 300, 'long' => 3600] : null,
                $model->promptCache,
                "{$model->provider}/{$model->id}",
            );
        }

        // Fable 5 is rebuilt to carry its fallbacks, and keeps both through that.
        $this->assertNotNull(Models::find(Models::ANTHROPIC, 'claude-fable-5')?->promptCache);
        $this->assertNotNull(Models::find(Models::ANTHROPIC, 'claude-fable-5')?->inputLimits);
    }

    public function testModelsDevsVerifiedEffortsApplyOnlyWhereTheEffortIsSentDirectly(): void
    {
        // Upstream's `applyModelsDevReasoningOptionMetadata()`, gated by
        // `supportsDirectReasoningEffort()` and run between the Anthropic compat arm and the
        // id rules. The tables carry no `effortLevelMap` until the next regeneration, so the rule is
        // driven here directly, with the map `getEffortThinkingLevelMap()` makes of
        // `{type: "effort", values: ["none", "low", "medium", "high"]}`.
        $effort = ['off' => 'none', 'minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => null, 'max' => null];
        $map = new \ReflectionMethod(BuiltinCatalog::class, 'thinkingLevelMap');
        $direct = new \ReflectionMethod(BuiltinCatalog::class, 'supportsDirectReasoningEffort');

        // Every Responses model takes it, and the id rules still come after it: gpt-5.2's `xhigh`.
        $this->assertTrue($direct->invoke(null, Api::OpenAiResponses, 'openai', 'https://api.openai.com/v1', 'gpt-5.2', null));
        $this->assertSame(
            [...$effort, 'off' => 'none', 'xhigh' => 'xhigh'],
            $map->invoke(null, 'openai', Api::OpenAiResponses, 'gpt-5.2', [], $effort),
        );

        // An Anthropic model only when it thinks adaptively.
        $this->assertTrue($direct->invoke(null, Api::AnthropicMessages, 'anthropic', '', 'claude-opus-4-8', AnthropicMessagesCompat::forBuiltIn('anthropic', 'claude-opus-4-8')));
        $this->assertFalse($direct->invoke(null, Api::AnthropicMessages, 'anthropic', '', 'claude-haiku-4-5', AnthropicMessagesCompat::forBuiltIn('anthropic', 'claude-haiku-4-5')));

        // A completions endpoint only with `thinkingFormat: "openai"` and `supportsReasoningEffort`
        // — Groq has both; xAI rejects `reasoning_effort` and Z.ai thinks in its own format.
        $this->assertTrue($direct->invoke(null, Api::OpenAiCompletions, 'groq', 'https://api.groq.com/openai/v1', 'x', null));
        $this->assertFalse($direct->invoke(null, Api::OpenAiCompletions, 'xai', 'https://api.x.ai/v1', 'x', null));
        $this->assertFalse($direct->invoke(null, Api::OpenAiCompletions, 'zai', 'https://api.z.ai/api/coding/paas/v4', 'x', null));
        // Copilot's completions compat says `reasoningEffort: false` outright.
        $this->assertFalse($direct->invoke(null, Api::OpenAiCompletions, Models::COPILOT, 'https://api.individual.githubcopilot.com', 'x', new OpenAiCompat(reasoningEffort: false)));
        $this->assertFalse($direct->invoke(null, Api::GoogleGenerativeAi, 'google', '', 'x', null));
    }

    public function testTheUsageHandedInIsNotRewritten(): void
    {
        $model = self::anyFrom(Models::ANTHROPIC);
        $usage = new Usage(1_000_000, 0, 0, 0, 0, new Cost());

        Models::cost($model, $usage);

        // Upstream's `calculateCost()` mutates its argument. A function that quietly
        // rewrites what it was given is how a total ends up counted twice.
        $this->assertSame(0.0, $usage->cost->total);
    }

    // ---- GitHub Copilot ------------------------------------------------------------------

    public function testEveryCopilotModelCarriesTheHeadersTheEndpointDemands(): void
    {
        foreach (self::of(Models::COPILOT) as $model) {
            // The endpoint is VS Code's and answers a request that does not claim to be
            // VS Code with a 4xx. A model missing these is a model that cannot be used.
            $this->assertSame('vscode-chat', $model->headers['Copilot-Integration-Id'] ?? null, $model->id);
            $this->assertStringStartsWith('GitHubCopilotChat/', $model->headers['User-Agent'] ?? '', $model->id);
        }
    }

    public function testCopilotSpeaksThreeApisAndTheIdDecidesWhich(): void
    {
        $apis = [];

        foreach (self::of(Models::COPILOT) as $model) {
            $apis[$model->api->value] = true;

            // The generator's rule, because Copilot's catalogue does not say which shape a model
            // speaks: Claude 4.x/5.x on Anthropic's Messages API (upstream's `isCopilotClaude`),
            // then upstream's `needsResponsesApi` — `gpt-`, `grok-`, `oswe`, `mai-` — on Responses,
            // the rest on completions. pig's Responses rule used to be `gpt-5` and `oswe` only, so
            // `gpt-6…`, `grok-…` and `mai-…`, which Copilot serves through /responses alone, were
            // sent to /chat/completions.
            $expected = match (true) {
                preg_match('/^claude-(haiku|sonnet|opus|fable)-[45]([.\-]|$)/', $model->id) === 1 => Api::AnthropicMessages,
                str_starts_with($model->id, 'gpt-') || str_starts_with($model->id, 'grok-')
                    || str_starts_with($model->id, 'oswe') || str_starts_with($model->id, 'mai-') => Api::OpenAiResponses,
                default => Api::OpenAiCompletions,
            };

            $this->assertSame($expected, $model->api, $model->id);
        }

        // All three present, which is why that table has an API column and none of the others
        // does. Counted as "all three" rather than to a number — see the class docblock.
        $this->assertArrayHasKey('anthropic-messages', $apis);
        $this->assertArrayHasKey('openai-completions', $apis);
        $this->assertArrayHasKey('openai-responses', $apis);
    }

    /**
     * A Copilot Claude carries what upstream's generator gives one: `forceAdaptiveThinking` and
     * `supportsTemperature: false` by the same id rules as Anthropic's own models, `supportsStrictTools`
     * (upstream #12332), `supportsMidConvoEffort` only on the managed-effort models (upstream #12316),
     * and Copilot's headers like every Copilot row.
     */
    public function testCopilotsClaudeModelsCarryAnthropicsCompatTheWayUpstreamsGeneratorWritesIt(): void
    {
        $sonnet = Models::find(Models::COPILOT, 'claude-sonnet-4.6');
        $haiku = Models::find(Models::COPILOT, 'claude-haiku-4.5');
        $opus = Models::find(Models::COPILOT, 'claude-opus-4.8');

        $this->assertNotNull($sonnet);
        $this->assertNotNull($haiku);
        $this->assertNotNull($opus);
        $this->assertInstanceOf(AnthropicMessagesCompat::class, $sonnet->compat);
        $this->assertTrue($sonnet->compat->forceAdaptiveThinking);
        $this->assertTrue($sonnet->compat->strictTools);
        $this->assertTrue($haiku->compat?->strictTools);
        $this->assertNull($sonnet->compat->supportsTemperature, 'Sonnet 4.6 still takes a temperature');
        // Haiku 4.5 thinks on a budget; its one flag is the eager-streaming refusal upstream lists.
        $this->assertNull($haiku->compat?->forceAdaptiveThinking);
        $this->assertFalse($haiku->compat?->supportsEagerToolInputStreaming);
        $this->assertFalse($opus->compat?->supportsTemperature);
        $this->assertNull($opus->compat?->supportsMidConvoEffort);
        $this->assertSame('vscode-chat', $sonnet->headers['Copilot-Integration-Id'] ?? null);
    }

    /**
     * Upstream #12316: "Copilot forwards per-message `output_config` effort, mid-conversation system
     * messages, and `tool_addition`/`tool_removal` blocks with their betas", applies `configuration_update`
     * effort items on GPT-6, and keeps Anthropic's cache lifetimes, so the prompt cache survives effort
     * and tool changes there and its Claude models are warmed.
     */
    public function testCopilotKeepsThePromptCacheAcrossEffortAndToolChanges(): void
    {
        $opus = Models::find(Models::COPILOT, 'claude-opus-5.5');
        $this->assertInstanceOf(AnthropicMessagesCompat::class, $opus?->compat);
        $this->assertTrue($opus->compat->supportsMidConvoEffort);
        $this->assertTrue($opus->compat->supportsMidConvoSystemMessages);
        $this->assertTrue($opus->compat->supportsMidConvoToolChanges);
        $this->assertSame(['short' => 300, 'long' => 3600], $opus->promptCache);

        // Opus 4.8 takes the in-place changes but not the per-message effort.
        $opus48 = Models::find(Models::COPILOT, 'claude-opus-4.8');
        $this->assertNull($opus48?->compat?->supportsMidConvoEffort);
        $this->assertTrue($opus48?->compat?->supportsMidConvoToolChanges);
        // Sonnet 4.6 takes neither.
        $this->assertNull(Models::find(Models::COPILOT, 'claude-sonnet-4.6')?->compat?->supportsMidConvoToolChanges);

        $this->assertTrue(Models::find(Models::COPILOT, 'gpt-6-sol')?->compat?->supportsMidConvoEffort);
        $this->assertNull(Models::find(Models::COPILOT, 'gpt-5.6-sol')?->compat?->supportsMidConvoEffort);
        $this->assertTrue(Models::find(Models::COPILOT, 'gpt-5.3-codex')?->compat?->supportsMidConvoSystemMessages);
        $this->assertTrue(Models::find(Models::COPILOT, 'mai-code-2-flash')?->compat?->supportsMidConvoSystemMessages);
        $this->assertNull(Models::find(Models::COPILOT, 'grok-4.7')?->compat?->supportsMidConvoSystemMessages);
    }

    /**
     * Upstream's generator writes each Claude's whole `thinkingLevelMap`, not only its `off`: `max`
     * on the adaptive 4.6 models, `xhigh` and `max` from Opus 4.7 on, the full map on the 5.5
     * overrides, `off: null` last where Anthropic's models.dev entry lists no thinking toggle
     * (upstream #12429), and Copilot's measured `minimal: "low"` overrides — key order included.
     *
     * **models.dev's efforts are not among them.** `applyModelsDevReasoningOptionMetadata()` runs
     * before `applyThinkingLevelMetadata()` writes `forceAdaptiveThinking` by id, and neither the
     * `anthropic` nor the Copilot arm of `loadModelsDevData()` writes it, so its gate
     * (`supportsDirectReasoningEffort()`) is false for every one of these rows. pig used to apply the
     * gate to the finished compat and gave Opus 4.6 models.dev's `{off: null, minimal: null, …}`.
     */
    public function testEveryClaudeCarriesUpstreamsWholeThinkingLevelMap(): void
    {
        $whole = ['minimal' => null, 'low' => 'low', 'medium' => 'medium', 'high' => 'high', 'xhigh' => 'xhigh', 'max' => 'max', 'off' => null];

        foreach ([
            [Models::ANTHROPIC, 'claude-haiku-4-5', []],
            [Models::ANTHROPIC, 'claude-opus-4-6', ['max' => 'max']],
            [Models::ANTHROPIC, 'claude-sonnet-4-6', ['max' => 'max']],
            [Models::ANTHROPIC, 'claude-opus-4-7', ['xhigh' => 'xhigh', 'max' => 'max']],
            [Models::ANTHROPIC, 'claude-sonnet-5', ['xhigh' => 'xhigh', 'max' => 'max']],
            // Opus 5 and Haiku 5.5 can be switched off (upstream #10753).
            [Models::ANTHROPIC, 'claude-opus-5', ['xhigh' => 'xhigh', 'max' => 'max']],
            [Models::ANTHROPIC, 'claude-opus-5-5', $whole],
            [Models::ANTHROPIC, 'claude-haiku-5-5', array_diff_key($whole, ['off' => true])],
            [Models::ANTHROPIC, 'claude-fable-5', ['xhigh' => 'xhigh', 'max' => 'max', 'off' => null]],
            [Models::COPILOT, 'claude-sonnet-4.6', ['max' => 'max', 'minimal' => 'low']],
            [Models::COPILOT, 'claude-opus-4.8', ['xhigh' => 'xhigh', 'max' => 'max', 'minimal' => 'low']],
            [Models::COPILOT, 'claude-sonnet-5.5', ['xhigh' => 'xhigh', 'max' => 'max', 'off' => null]],
            [Models::COPILOT, 'claude-opus-5.5', $whole],
        ] as [$provider, $id, $map]) {
            $model = Models::find($provider, $id);
            $this->assertNotNull($model, "{$provider}/{$id}");
            $this->assertSame($map, $model->thinkingLevelMap, "{$provider}/{$id}");
        }

        // What the map is for: xhigh offered where it is named, and refused where it is not.
        $this->assertTrue(Models::find(Models::ANTHROPIC, 'claude-opus-4-7')?->supportsXhigh());
        $this->assertFalse(Models::find(Models::ANTHROPIC, 'claude-opus-4-6')?->supportsXhigh());
    }

    /**
     * `off` is no level at all — `{off: null}` — only where upstream's catalogue says so: on a Claude
     * whose Anthropic models.dev entry lists no thinking toggle, on every host that serves it
     * (upstream #12429). Needed now that a turn without thinking says `{type: "disabled"}`: without the mark
     * such a model would be sent an off it does not have. Every other Claude keeps `off` — Sonnet 4.6
     * and Sonnet 5 included, which models.dev's efforts used to take it from here.
     */
    /** Upstream 0d1793c2: Fable 5.2 is gated as 5.1, and keeps only fallbacks that take per-message effort. */
    public function testFable52IsGatedLikeFable51(): void
    {
        $direct = Models::find(Models::ANTHROPIC, 'claude-fable-5-2');
        $this->assertNotNull($direct);
        $compat = $direct->compat;
        $this->assertInstanceOf(AnthropicMessagesCompat::class, $compat);
        $this->assertTrue($compat->supportsMidConvoEffort);
        $this->assertTrue($compat->supportsMidConvoSystemMessages);
        $this->assertFalse($direct->hasThinkingLevel('off'));
        // Opus 4.8 cannot take per-message effort, so it is dropped from Fable 5.2's fallbacks.
        $this->assertSame(['claude-opus-5'], array_column($compat->allowedFallbackModels ?? [], 'model'));
        $this->assertTrue(AnthropicMessagesCompat::forBuiltIn('openrouter', 'anthropic/claude-fable-5.2')?->supportsMidConvoEffort);
    }

    public function testTheClaudeModelsThatCannotStopThinkingSaySo(): void
    {
        foreach ([
            [Models::ANTHROPIC, 'claude-fable-5'], [Models::ANTHROPIC, 'claude-fable-5-1'], [Models::ANTHROPIC, 'claude-fable-5-2'],
            [Models::ANTHROPIC, 'claude-opus-5-5'], [Models::ANTHROPIC, 'claude-sonnet-5-5'],
            [Models::COPILOT, 'claude-fable-5'], [Models::COPILOT, 'claude-fable-5.1'],
            [Models::COPILOT, 'claude-opus-5.5'],
            // Upstream #12429: the hosts the per-provider lists missed, which 400 on `disabled`.
            [Models::COPILOT, 'claude-sonnet-5.5'],
            ['cloudflare-ai-gateway', 'claude-opus-5-5'], ['cloudflare-ai-gateway', 'claude-sonnet-5-5'],
            ['vercel-ai-gateway', 'anthropic/claude-opus-5.5'], ['vercel-ai-gateway', 'anthropic/claude-opus-5.5-batch'],
            ['vercel-ai-gateway', 'anthropic/claude-sonnet-5.5'],
            [Models::AMAZON_BEDROCK, 'us.anthropic.claude-opus-5-5'], [Models::AMAZON_BEDROCK, 'global.anthropic.claude-sonnet-5-5'],
        ] as [$provider, $id]) {
            $model = Models::find($provider, $id);
            $this->assertNotNull($model, "{$provider}/{$id}");
            $this->assertFalse($model->hasThinkingLevel('off'), "{$provider}/{$id}");
        }

        foreach ([
            [Models::ANTHROPIC, 'claude-haiku-4-5'], [Models::ANTHROPIC, 'claude-opus-4-5'],
            [Models::ANTHROPIC, 'claude-sonnet-4-6'], [Models::ANTHROPIC, 'claude-sonnet-5'],
            [Models::ANTHROPIC, 'claude-opus-4-6'], [Models::ANTHROPIC, 'claude-opus-4-8'],
            [Models::COPILOT, 'claude-sonnet-4.6'], [Models::COPILOT, 'claude-opus-4.8'],
            [Models::AMAZON_BEDROCK, 'us.anthropic.claude-haiku-5-5'],
            // Managed effort, but they accept disabled thinking (upstream #10753).
            [Models::ANTHROPIC, 'claude-opus-5'], [Models::ANTHROPIC, 'claude-haiku-5-5'],
        ] as [$provider, $id]) {
            $model = Models::find($provider, $id);
            $this->assertNotNull($model, "{$provider}/{$id}");
            $this->assertTrue($model->hasThinkingLevel('off'), "{$provider}/{$id}");
        }
    }

    public function testCopilotsCompletionsModelsSayWhatCopilotRejects(): void
    {
        $model = self::copilotSpeaking(Api::OpenAiCompletions);

        $this->assertNotNull($model->compat, $model->id);
        // Attached to the model rather than detected from the host, because the base URL is
        // whatever the token says: an enterprise install answers at `copilot-api.<domain>`.
        $this->assertFalse($model->compat->store);
        $this->assertFalse($model->compat->developerRole);
    }

    /**
     * Upstream #12019 / #12110: `reasoning_effort` goes to a Copilot completions model whose models.dev
     * entry lists effort levels, and those levels are its thinking levels; it used to be off for all.
     */
    public function testCopilotsCompletionsModelsWithEffortLevelsAreSentTheirEffort(): void
    {
        $argon = Models::find(Models::COPILOT, 'gemini-4-argon');
        $this->assertInstanceOf(OpenAiCompat::class, $argon?->compat);
        $this->assertTrue($argon->compat->reasoningEffort);
        $this->assertSame(['low', 'medium', 'high'], $argon->supportedThinkingLevels());

        $kimi = Models::find(Models::COPILOT, 'kimi-k3');
        $this->assertTrue($kimi?->compat instanceof OpenAiCompat && $kimi->compat->reasoningEffort === true);
        $this->assertSame(['low', 'high', 'max'], $kimi->supportedThinkingLevels());
    }

    public function testCopilotsResponsesModelsSayOnlyThatGptFiveAndLaterTakeGrammarTools(): void
    {
        // Upstream's generator writes two things into a Copilot Responses model's compat:
        // `supportsOpenAIGrammarTools`, for `gpt-<n>` with n >= 5, and — for the ids in its
        // `OPENAI_MID_CONVO_SYSTEM_MESSAGE_MODEL_IDS` — `supportsMidConvoSystemMessages`, and for those
        // also in `OPENAI_ADDITIONAL_TOOLS_MODEL_IDS` `supportsAdditionalTools`
        // (`applyOpenAIResponsesTranscriptMetadata()`; no tool search, which is "not verified through
        // those proxies"). And `supportsStrictMode` on every one (upstream #12286), so `grok-…` and
        // `mai-…` carry that alone.
        // Upstream #12316 adds mid-conversation system messages for gpt-5.3-codex and the MAI-Code
        // models, and `supportsMidConvoEffort` for the GPT-6 family.
        $topLevelTools = ['gpt-5.4', 'gpt-5.4-mini', 'gpt-5.4-pro', 'gpt-5.5'];
        $transcript = [...$topLevelTools, 'gpt-5.6-sol', 'gpt-5.6-terra', 'gpt-5.6-luna', 'gpt-6-astra', 'gpt-6-sol', 'gpt-6-luna', 'gpt-6.1-sol', 'gpt-6.1-terra', 'gpt-6.2-astra', 'gpt-6.2-sol'];
        $midConvoEffort = ['gpt-6-astra', 'gpt-6-sol', 'gpt-6-luna', 'gpt-6.1-sol', 'gpt-6.1-terra', 'gpt-6.2-astra', 'gpt-6.2-sol'];

        foreach (self::of(Models::COPILOT) as $model) {
            if ($model->api !== Api::OpenAiResponses) {
                continue;
            }

            if (in_array($model->id, $topLevelTools, true)) {
                $this->assertEquals(new OpenAiCompat(strictMode: true, grammarTools: true, supportsMidConvoSystemMessages: true), $model->compat, $model->id);
            } elseif (in_array($model->id, $transcript, true)) {
                $this->assertEquals(new OpenAiCompat(strictMode: true, grammarTools: true, supportsMidConvoSystemMessages: true, supportsAdditionalTools: true, supportsMidConvoEffort: in_array($model->id, $midConvoEffort, true) ? true : null), $model->compat, $model->id);
            } elseif ($model->id === 'gpt-5.3-codex') {
                $this->assertEquals(new OpenAiCompat(strictMode: true, grammarTools: true, supportsMidConvoSystemMessages: true), $model->compat, $model->id);
            } elseif (str_starts_with($model->id, 'mai-code-')) {
                $this->assertEquals(new OpenAiCompat(strictMode: true, supportsMidConvoSystemMessages: true), $model->compat, $model->id);
            } elseif (preg_match('/^gpt-(\d+)/', $model->id, $match) === 1 && (int) $match[1] >= 5) {
                $this->assertEquals(new OpenAiCompat(strictMode: true, grammarTools: true), $model->compat, $model->id);
            } else {
                $this->assertEquals(new OpenAiCompat(strictMode: true), $model->compat, $model->id);
            }
        }
    }

    public function testOpenAisToolSearchModelsSayTheyTakeToolSearchAndTranscriptAdditions(): void
    {
        // `applyOpenAIToolSearchMetadata()` and `applyOpenAIResponsesTranscriptMetadata()` on direct
        // OpenAI: tool search, additional tools and mid-conversation system messages, for the ids
        // in `OPENAI_TOOL_SEARCH_MODEL_IDS` and no others. Carried for the session file and a
        // gateway; pig has no tool search or mid-conversation tool additions to read them.
        $search = Models::find('openai', 'gpt-5.6-luna')?->compat;
        $this->assertInstanceOf(OpenAiCompat::class, $search);
        $this->assertTrue($search->supportsToolSearch);
        $this->assertTrue($search->supportsAdditionalTools);
        $this->assertTrue($search->supportsMidConvoSystemMessages);

        // Upstream #11415: GPT-5.5 and older put tools loaded through tool search or
        // `additional_tools` in a namespace and reject replayed calls without it, so they declare
        // their tools at the top level — and keep mid-conversation system messages.
        foreach (['gpt-5.4', 'gpt-5.4-mini', 'gpt-5.4-pro', 'gpt-5.5'] as $id) {
            $topLevel = Models::find('openai', $id)?->compat;
            $this->assertInstanceOf(OpenAiCompat::class, $topLevel, $id);
            $this->assertNull($topLevel->supportsToolSearch, $id);
            $this->assertNull($topLevel->supportsAdditionalTools, $id);
            $this->assertTrue($topLevel->supportsMidConvoSystemMessages, $id);
        }

        $plain = Models::find('openai', 'gpt-5.2')?->compat;
        $this->assertInstanceOf(OpenAiCompat::class, $plain);
        $this->assertNull($plain->supportsToolSearch);
        $this->assertNull($plain->supportsMidConvoSystemMessages);

        // Copilot's Kimi K3 on completions: system text mid-conversation, and no tool additions,
        // because "GitHub Copilot forwards K3 text but silently drops its tool-bearing message".
        $kimi = Models::find(Models::COPILOT, 'kimi-k3')?->compat;
        $this->assertInstanceOf(OpenAiCompat::class, $kimi);
        $this->assertTrue($kimi->supportsMidConvoSystemMessages);
        $this->assertNull($kimi->supportsMidConvoToolAdditions);
    }

    public function testACopilotConversationIsPricedAtModelsDevsListPricesAsUpstreamPricesIt(): void
    {
        // Upstream's generator writes models.dev's list prices on Copilot rows. pig used to price
        // them at zero — "a subscription" — so `/session` said $0.00 where pi says what the same
        // tokens are worth, and a Copilot conversation could not be compared with any other.
        $gpt = Models::find(Models::COPILOT, 'gpt-6-sol');
        $this->assertNotNull($gpt);
        $this->assertSame(2.0, $gpt->pricing->input);
        $this->assertSame(10.0, $gpt->pricing->output);
        $this->assertSame(0.2, $gpt->pricing->cacheRead);
        $this->assertCount(1, $gpt->pricing->tiers);
        $this->assertSame(272_000, $gpt->pricing->tiers[0]->inputTokensAbove);

        $opus = Models::find(Models::COPILOT, 'claude-opus-5.5');
        $this->assertNotNull($opus);
        $this->assertSame([4.0, 20.0, 0.2, 5.0], [$opus->pricing->input, $opus->pricing->output, $opus->pricing->cacheRead, $opus->pricing->cacheWrite]);
    }

    public function testCopilotsExtendedWindowsAreUpstreamsOneMillionForEveryListedId(): void
    {
        // `GITHUB_COPILOT_EXTENDED_CONTEXT_MODELS`: GitHub's 1,000,000 for every id it lists. pig had
        // five of them at models.dev's 1,050,000 — a window past the real one, where compaction
        // fires too late — and the ids not on the list keep the catalogue's figure.
        foreach (['claude-opus-4.8', 'claude-sonnet-4.6', 'claude-sonnet-5', 'claude-fable-5', 'claude-opus-5.5', 'gpt-5.3-codex', 'gpt-6-astra', 'gpt-6-sol', 'gpt-6-luna'] as $id) {
            $this->assertSame(1_000_000, Models::find(Models::COPILOT, $id)?->contextWindow, $id);
        }

        $this->assertSame(1_050_000, Models::find(Models::COPILOT, 'gpt-6.1-sol')?->contextWindow);
    }

    // ---- finding a model to make a point with --------------------------------------------

    /** @return list<Model> */
    private static function of(string $provider): array
    {
        $models = array_values(array_filter(
            Models::all(),
            static fn (Model $model): bool => $model->provider === $provider,
        ));

        self::assertNotEmpty($models, "the table has no {$provider} models at all");

        return $models;
    }

    private static function anyFrom(string $provider): Model
    {
        return self::of($provider)[0];
    }

    private static function copilotSpeaking(Api $api): Model
    {
        foreach (self::of(Models::COPILOT) as $model) {
            if ($model->api === $api) {
                return $model;
            }
        }

        self::fail("Copilot has no {$api->value} models, so the rule about them is untested");
    }

    /**
     * An id a reseller and a direct provider both claim, whose the direct one is, and the reseller.
     *
     * @return array{0: string, 1: string, 2: string}
     */
    private static function sharedId(): array
    {
        $direct = [];

        foreach (Models::all() as $model) {
            if (!Models::isResold($model->provider)) {
                $direct[$model->id] ??= $model->provider;
            }
        }

        foreach (Models::all() as $model) {
            if (Models::isResold($model->provider) && isset($direct[$model->id])) {
                return [$model->id, $direct[$model->id], $model->provider];
            }
        }

        // Not a skip: no shared id means `RESOLD` has nothing to arbitrate and the rule it
        // exists for is untested, which is worth failing over.
        self::fail('no id is claimed by both a reseller and a direct provider');
    }

    /** Upstream #11679 and #12395: Copilot's two decision models, with Copilot's headers. */
    public function testCopilotsDecisionModelsAreClassifiersWithCopilotsHeaders(): void
    {
        $models = array_values(array_filter(
            BuiltinCatalog::classifiers(),
            static fn (\Pig\Ai\ClassifierModel $model): bool => $model->provider === 'github-copilot',
        ));

        $this->assertSame(['gpt-6-luna-decisions', 'microsoft-decision-1'], array_map(static fn (\Pig\Ai\ClassifierModel $m): string => $m->id, $models));
        [$luna, $decision] = $models;
        $this->assertSame(\Pig\Ai\ClassifierApi::OpenAiDecisions, $luna->api);
        $this->assertSame(['text', 'image'], $luna->input);
        $this->assertSame(872_000, $luna->contextWindow);
        // OpenAI's Decisions price, shared with `openai/gpt-6-luna`.
        $openai = Models::findOfType(\Pig\Ai\ModelType::Classifier, 'openai', 'gpt-6-luna');
        $this->assertEquals($openai?->pricing, $luna->pricing);
        $this->assertSame(\Pig\Ai\ClassifierApi::TypesafeSystemOne, $decision->api);
        $this->assertSame(32_768, $decision->contextWindow);

        foreach ($models as $model) {
            $this->assertSame('vscode-chat', $model->headers['Copilot-Integration-Id'] ?? null);
        }
    }

    /**
     * Copilot serves System One under `/v1`, where its chat APIs have no prefix, at the account's
     * endpoint: the token's for a sign-in, the default for a key that names none.
     */
    public function testACopilotClassificationGoesToTheAccountsV1(): void
    {
        $resolve = new \ReflectionMethod(Models::class, 'copilotV1');

        // System One (`/v1/systemone`) and, upstream #12395, Decisions (`/v1/decisions`).
        foreach (['microsoft-decision-1', 'gpt-6-luna-decisions'] as $id) {
            $model = Models::findOfType(\Pig\Ai\ModelType::Classifier, 'github-copilot', $id);
            $this->assertInstanceOf(\Pig\Ai\ClassifierModel::class, $model);
            $this->assertSame(
                'https://api.enterprise.githubcopilot.com/v1',
                $resolve->invoke(null, $model, 'tid=x;proxy-ep=proxy.enterprise.githubcopilot.com;st=dotcom')->baseUrl,
            );
            $this->assertSame('https://api.individual.githubcopilot.com/v1', $resolve->invoke(null, $model, 'ghp_a-plain-key')->baseUrl);
        }

        $other = array_values(array_filter(BuiltinCatalog::classifiers(), static fn (\Pig\Ai\ClassifierModel $m): bool => $m->provider === 'opencode'))[0];
        $this->assertSame($other, $resolve->invoke(null, $other, 'k'), 'any other System One model goes as it is');
        $openai = Models::findOfType(\Pig\Ai\ModelType::Classifier, 'openai', 'gpt-6-luna');
        $this->assertSame($openai, $resolve->invoke(null, $openai, 'sk-k'), 'and any other Decisions model');
    }
}
