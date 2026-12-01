<?php

declare(strict_types=1);

namespace Pig\Ai;

/**
 * What an Amazon Bedrock model says about itself — upstream's `BedrockCompat`
 * (`providers/compat-schema.ts`, `BedrockCompatSchema`): "Compatibility settings for Amazon Bedrock
 * models."
 *
 * Two keys, as upstream has them. Upstream's generator writes `{supportsStrictMode: true}` on every
 * Bedrock row models.dev lists with `structured_output: true`; `Providers\Bedrock` reads it as
 * `model.compat?.supportsStrictMode ?? false` and sends a tool's `strict: true` only then. And
 * `{supportsReasoningReplay: false}` on the Kimi K3 family (upstream #12555), whose earlier
 * reasoning `Providers\Bedrock` then leaves out of the request.
 */
final readonly class BedrockCompat
{
    /**
     * @param bool|null $supportsStrictMode "Whether the model supports Bedrock strict tool schemas."
     *        Null is upstream's undefined, read as false
     * @param bool|null $supportsReasoningReplay "Whether the model accepts reasoning blocks from earlier
     *        assistant messages. When false, earlier reasoning is not sent back." Null is upstream's
     *        undefined, read as true
     */
    public function __construct(
        public ?bool $supportsStrictMode = null,
        public ?bool $supportsReasoningReplay = null,
    ) {
    }
}
