<?php

declare(strict_types=1);

namespace Pig\Ai;

/**
 * The wire protocol a model speaks.
 *
 * Distinct from the provider: Groq, Cerebras and OpenRouter are different providers
 * that all speak `openai-completions`.
 */
enum Api: string
{
    case OpenAiCompletions = 'openai-completions';
    case OpenAiResponses = 'openai-responses';
    case AnthropicMessages = 'anthropic-messages';
    case GoogleGenerativeAi = 'google-generative-ai';
    /** Gemini on Vertex AI (`Providers\GoogleVertex`), upstream's `google-vertex`. */
    case GoogleVertex = 'google-vertex';
    /** Amazon Bedrock's ConverseStream (`Providers\Bedrock`), upstream's `bedrock-converse-stream`. */
    case BedrockConverseStream = 'bedrock-converse-stream';
    /** Mistral's own chat API (`Providers\Mistral`), upstream's `mistral-conversations`. */
    case MistralConversations = 'mistral-conversations';
    /** The Responses API on an Azure OpenAI resource (`Providers\AzureOpenAiResponses`), upstream's `azure-openai-responses`. */
    case AzureOpenAiResponses = 'azure-openai-responses';
    /** The Responses API on ChatGPT's Codex backend (`Providers\OpenAiCodexResponses`), upstream's `openai-codex-responses`. */
    case OpenAiCodexResponses = 'openai-codex-responses';
    /** Google's Interactions API on the Google AI Ultra plan (`Providers\GoogleInteractions`), upstream's `google-interactions`. */
    case GoogleInteractions = 'google-interactions';

    /**
     * A protocol an extension brought: `Stream::start()` finds the implementation through
     * `Extension\ProviderRegistry::apiFor()` by the model's provider name. One case for every
     * such protocol rather than one each, because an enum is closed and an extension is not —
     * the provider name is the discriminator the registry needs, and it is on the model already.
     */
    case Extension = 'extension';

    /**
     * A virtual model — upstream's `VIRTUAL_MODEL_API`: a catalogue entry that routes each request
     * to a physical model and never reaches a provider itself. `Stream` refuses one by name; the
     * session routes it first (`Pig\CodingAgent\VirtualModelRegistry`).
     */
    case Virtual = 'pi-virtual';
}
