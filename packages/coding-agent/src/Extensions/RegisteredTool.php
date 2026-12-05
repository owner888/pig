<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Extensions;

use Pig\CodingAgent\Packages\PathMetadata;

/** One tool that loaded, and the file it came from. */
final readonly class RegisteredTool
{
    /** @var array<string,mixed> The provenance of the owning declaration. */
    public array $sourceInfo;

    public function __construct(
        /** As it was written in the settings, or as it was found on disk. */
        public string $path,
        public string $resolvedPath,
        public ToolDefinition $tool,
        ?array $sourceInfo = null,
    ) {
        $this->sourceInfo = $sourceInfo ?? (new PathMetadata('sdk', 'temporary', 'top-level'))->sourceInfo($path);
    }
}
