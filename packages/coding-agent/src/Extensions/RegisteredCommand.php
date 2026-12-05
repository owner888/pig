<?php

declare(strict_types=1);

namespace Pig\CodingAgent\Extensions;

use Closure;

/** A slash command a hook added, and what to run when someone types it. */
final readonly class RegisteredCommand
{
    /**
     * @param Closure(string, ExtensionContext): void $handler receives ExtensionCommandContext for user commands
     * @param (Closure(string): ?array)|null $getArgumentCompletions returns a local list of AutocompleteItem
     */
    public function __construct(
        public string $name,
        public string $description,
        public Closure $handler,
        /** @var array<string,mixed> Upstream's SourceInfo. */
        public array $sourceInfo,
        public ?Closure $getArgumentCompletions = null,
    ) {
    }
}
