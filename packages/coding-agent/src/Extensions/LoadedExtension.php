<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Extensions;

use Pig\CodingAgent\Packages\PathMetadata;

/**
 * An extension that loaded successfully.
 */
final readonly class LoadedExtension
{
    /** @var array<string,mixed> Upstream's SourceInfo. */
    public array $sourceInfo;

    public function __construct(
        public string $path,
        public string $resolved,
        public string $name,
        public ExtensionApi $api,
        ?array $sourceInfo = null,
    ) {
        $this->sourceInfo = $sourceInfo ?? (new PathMetadata('sdk', 'temporary', 'top-level'))->sourceInfo($path);
    }
}
